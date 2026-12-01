import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes, randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { createServer as createHttpServer } from 'node:http';
import { createServer } from 'node:net';
import { setTimeout as delay } from 'node:timers/promises';
import { performance } from 'node:perf_hooks';

const host = '127.0.0.1';
const workerCount = Number(process.env.FOH_QA_MIXED_WORKERS ?? 4);
assert.ok([4, 8, 12].includes(workerCount), 'Use 4, 8 or 12 local PHP workers.');
const opcache = process.env.FOH_QA_MIXED_OPCACHE === '1';
const paceMs = Number(process.env.FOH_QA_MIXED_PACE_MS ?? 0);
assert.ok(Number.isInteger(paceMs) && paceMs >= 0 && paceMs <= 1000, 'Use an interval from 0 to 1000 ms.');
const ports = Array.from({length: workerCount}, (_, index) => 8192 + index);
const php = process.env.FOH_QA_PHP_BINARY || 'php';
const run = randomUUID();
const password = 'QA!' + randomBytes(24).toString('hex');
const selectedCounts = process.argv.slice(2).map(Number);
const counts = selectedCounts.length ? selectedCounts : [1, 5, 20];
const recoverPayment = process.env.FOH_QA_RECOVER_PAYMENT === '1';
assert.ok(counts.every(count => [1, 5, 20].includes(count)) && new Set(counts).size === counts.length);
if (recoverPayment) assert.deepEqual(counts, [1], 'Isolate the restarted cashier worker in the one-hotel scenario.');
assert.equal(process.env.FOH_QA_LOCAL_WRITES, 'isolated-fixture');
assert.ok(process.env.DB_USERNAME && process.env.DB_PASSWORD, 'Specify the local PostgreSQL QA credentials.');
const env = {
    ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false', APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    DB_URL: '', DB_CONNECTION: 'pgsql', DB_HOST: host, DB_PORT: '55432', DB_DATABASE: 'foh_qa_performance',
    CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', LOG_CHANNEL: 'null',
    STAFF_REALTIME_ENABLED: 'false', PMS_PUSH_ENABLED: 'false', FINANCE_SIMPLIFIED_CASHIER_MODE: 'true',
    FINANCE_ENABLE_VERIFIED_SETTLEMENT: 'true', FINANCE_ENABLE_LIVE_FOLIO_TAX: 'false',
    FINANCE_ENABLE_EXPENSE_POSTING: recoverPayment ? 'true' : 'false',
};

function fixture(mode, value) {
    const result = spawnSync(php, ['scripts/qa-local-mixed-fixture.php', mode], {env, encoding: 'utf8', input: JSON.stringify(value)});
    assert.equal(result.status, 0, `Fixture ${mode}: ${result.stderr || result.error?.code || 'failed'}`);
    return JSON.parse(result.stdout);
}

const workers = [];
const sessions = [];
let inFlight = 0;
let peakInFlight = 0;
for (const port of ports) {
    const check = createServer().listen(port, host);
    await once(check, 'listening');
    await new Promise((resolve, reject) => check.close(error => error ? reject(error) : resolve()));
}

const url = (worker, path) => `http://${host}:${ports[worker]}/api/v1${path}`;

function plusDays(date, days) {
    const point = new Date(date + 'T00:00:00Z');
    point.setUTCDate(point.getUTCDate() + days);
    return point.toISOString().slice(0, 10);
}

async function http(worker, path, {token, data, status = 200, method = data === undefined ? 'GET' : 'POST', samples, kind} = {}) {
    const started = performance.now();
    const headers = {Accept: 'application/json', ...(token ? {Authorization: 'Bearer ' + token} : {})};
    if (data !== undefined) headers['Content-Type'] = 'application/json';
    if (samples) peakInFlight = Math.max(peakInFlight, ++inFlight);
    try {
        const response = await fetch(url(worker, path), {method, headers, body: data === undefined ? undefined : JSON.stringify(data),
            signal: AbortSignal.timeout(45000), redirect: 'error'});
        const body = await response.json();
        samples?.push({kind, ms: performance.now() - started, serverError: response.status >= 500});
        assert.equal(response.status, status, `${method} ${path} HTTP ${response.status}: ${body.message ?? ''}`);
        return body.data;
    } finally {
        if (samples) inFlight--;
    }
}

async function ready(worker, process) {
    for (let attempt = 0; attempt < 40; attempt++) {
        assert.equal(process.exitCode, null, 'A benchmark worker exited early.');
        const reply = await fetch(url(worker, '/health'), {signal: AbortSignal.timeout(1500)}).catch(() => null);
        if (reply?.ok) return;
        await delay(250);
    }
    throw new Error('Benchmark worker did not become ready.');
}

async function startWorker(index) {
    const child = spawn(php, ['-d', `opcache.enable_cli=${Number(opcache)}`, '-S', `${host}:${ports[index]}`,
        '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
        {cwd: 'public', env, stdio: 'ignore'});
    workers[index] = {child, closed: once(child, 'exit')};
    await ready(index, child);
}

async function stopWorker({child, closed}) {
    child.kill();
    await closed;
}

async function signIn(property, role, worker) {
    const {token} = await http(worker, '/auth/login', {data: {email: property.staff[role].email, password}});
    const session = {worker, token};
    sessions.push(session);
    const profile = await http(worker, '/auth/me', {token});
    assert.deepEqual(profile.hotels.map(hotel => [hotel.name, hotel.role]), [[property.name, role]]);
    property.actors[role] = session;
}

async function connect(properties) {
    // Limit login concurrency and warm the authenticated property on the actual worker used by each actor.
    for (const [index, property] of properties.entries()) {
        property.actors = {};
        for (const [offset, role] of ['admin', 'front_desk', 'housekeeping'].entries()) {
            await signIn(property, role, (index + offset) % ports.length);
        }
    }
}

async function postWithLostResponse(property, path, data) {
    const session = property.actors.front_desk;
    const {worker, token} = session;
    const receipt = Promise.withResolvers();
    const proxy = createHttpServer(async (incoming, response) => {
        try {
            assert.equal(incoming.method, 'POST');
            assert.equal(incoming.url, '/receipt');
            assert.ok(incoming.headers.authorization === `Bearer ${token}`, 'Unexpected proxy caller.');
            const chunks = [];
            for await (const chunk of incoming) chunks.push(chunk);
            const original = await http(worker, path, {token, status: 201, data: JSON.parse(Buffer.concat(chunks))});
            receipt.resolve(original);
        } catch (error) {
            receipt.reject(error);
        } finally {
            response.destroy();
        }
    }).listen(0, host);
    let payment;
    try {
        await once(proxy, 'listening');
        const lost = fetch(`http://${host}:${proxy.address().port}/receipt`, {method: 'POST',
            headers: {'Content-Type': 'application/json', Authorization: `Bearer ${token}`},
            body: JSON.stringify(data), signal: AbortSignal.timeout(10000)});
        [payment] = await Promise.all([receipt.promise,
            assert.rejects(lost, error => error instanceof TypeError && error.cause?.code === 'UND_ERR_SOCKET')]);
    } finally {
        proxy.closeAllConnections();
        await new Promise((resolve, reject) => proxy.close(error => error ? reject(error) : resolve()));
    }

    const oldPid = workers[worker].child.pid;
    await stopWorker(workers[worker]);
    await startWorker(worker);
    assert.notEqual(workers[worker].child.pid, oldPid);
    await http(worker, '/auth/logout', {token, method: 'POST'});
    sessions.splice(sessions.indexOf(session), 1);
    await http(worker, path, {token, data, status: 401});
    await signIn(property, 'front_desk', worker);
    return {payment, oldPid, newPid: workers[worker].child.pid};
}

function summary(samples) {
    const times = samples.map(sample => sample.ms).sort((left, right) => left - right);
    const at = fraction => Math.round(times[Math.ceil(times.length * fraction) - 1]);
    return {requests: times.length, p50Ms: at(0.50), p95Ms: at(0.95), maxMs: at(1),
        serverErrors: samples.filter(sample => sample.serverError).length};
}

async function hotelMix(property, phase, samples) {
    const {hotel, staff, type, rate, guest, date, lastDeparture, rooms, actors} = property;
    const futureStart = [date, lastDeparture, new Intl.DateTimeFormat('en-CA', {timeZone: 'Asia/Manila',
        year: 'numeric', month: '2-digit', day: '2-digit'}).format(new Date())].sort().at(-1);
    const key = `${run}-${phase}-${hotel}`;
    const local = `/hotels/${hotel}`;
    const messageBase = '/staff-messaging/conversations';
    const request = async (role, kind, path, options = {}) => {
        const {worker, token} = actors[role];
        if (paceMs) await delay(paceMs);
        return http(worker, local + path, {...options, token, samples, kind});
    };
    const admin = (kind, path, options) => request('admin', kind, path, options);
    const desk = (kind, path, options) => request('front_desk', kind, path, options);
    const cleaner = (kind, path, options) => request('housekeeping', kind, path, options);
    const room = rooms[phase];
    const clientId = randomUUID();
    let recovery;
    const backgroundReads = (async () => {
        for (let i = 0; i < 3; i++) {
            await cleaner('inbox', messageBase);
            await cleaner('housekeeping queue', '/housekeeping-tasks');
        }
    })();
    const housekeeping = (async () => {
        const task = await admin('create cleaning task', '/housekeeping-tasks', {
            status: 201, data: {roomId: room, type: 'stayover', assignedUserId: staff.housekeeping.id, note: key},
        });
        const path = `/housekeeping-tasks/${task.id}`;
        const started = await cleaner('start cleaning', path, {method: 'PATCH', data: {expectedRevision: task.revision, status: 'in_progress'}});
        const finished = await cleaner('finish cleaning', path, {method: 'PATCH', data: {
            expectedRevision: started.revision, status: 'done', checkedItems: started.checklist.map(item => item.key),
        }});
        assert.equal(finished.status, 'done');
        return Number(task.id);
    })();
    const messaging = (async () => {
        const conversation = await admin('create conversation', messageBase, {data: {member_ids: [staff.housekeeping.id]}});
        const path = `${messageBase}/${conversation.id}`;
        const payload = {body: `Synthetic mixed workload ${key}`, client_id: clientId};
        const message = await admin('send message', path + '/messages', {data: payload});
        const repeat = await admin('replay message', path + '/messages', {data: payload});
        assert.equal(repeat.id, message.id);
        const inbox = await cleaner('inbox', messageBase);
        assert.equal(inbox.find(entry => entry.id === conversation.id).unread, 1);
        await cleaner('read message', path + '/read', {data: {message_id: message.id}});
        return Number(conversation.id);
    })();
    const finance = (async () => {
        const stay = {idempotencyKey: key, guestId: guest, roomTypeId: type, ratePlanId: rate,
            checkIn: plusDays(futureStart, phase + 1), checkOut: plusDays(futureStart, phase + 2)};
        const booking = await desk('create booking', '/bookings', {status: 201, data: stay});
        const repeat = await desk('replay booking', '/bookings', {data: stay});
        assert.equal(repeat.id, booking.id);
        await desk('assign room', `/bookings/${booking.id}/assign-room`, {method: 'PATCH', data: {roomId: room}});
        const shift = await desk('open shift', '/cashier-shifts', {status: 201, data: {openingFloatMinor: 50000}});
        const cash = {requestKey: key, reference: key, amountMinor: 112000, cashTenderedMinor: 120000, changeGivenMinor: 8000};
        const endpoint = `/cashier-shifts/${shift.id}/bookings/${booking.id}/cash-receipts`;
        let payment;
        if (recoverPayment) {
            const result = await postWithLostResponse(property, local + endpoint, cash);
            payment = result.payment;
            recovery = {oldPid: result.oldPid, newPid: result.newPid, shift: Number(shift.id), payment: Number(payment.paymentId)};
        } else {
            payment = await desk('record payment', endpoint, {status: 201, data: cash});
        }
        const replay = await desk('replay payment', endpoint, {data: cash});
        assert.equal(replay.paymentId, payment.paymentId);
        assert.equal(replay.replayed, true);
        assert.equal(payment.status, 'staff_confirmed');
        let countedCashMinor = 162000;
        if (recovery) {
            await desk('reject modified retry', endpoint, {status: 409, data: {
                ...cash, cashTenderedMinor: cash.cashTenderedMinor + 1000, changeGivenMinor: cash.changeGivenMinor + 1000,
            }});
            await admin('set routine expense policy', '/expenses/policy', {method: 'PUT',
                data: {routineLimitMinor: 10000, reason: 'Synthetic recovery fixture.'}});
            const expense = await desk('record expense', `/cashier-shifts/${shift.id}/expense-payouts`, {status: 201, data: {
                requestKey: 'recover-expense-' + run, payee: 'QA paper supplies', description: 'Synthetic recovery drill expense',
                department: 'rooms', category: 'cleaning_supplies', serviceDate: date, amountMinor: 5000,
            }});
            recovery.expense = Number(expense.expenseId);
            recovery.journal = Number(expense.journalId);
            countedCashMinor -= 5000;
        }
        const close = await desk('submit shift', `/cashier-shifts/${shift.id}/close`, {data: {countedCashMinor}});
        assert.equal(close.expectedCashMinor, countedCashMinor);
        assert.equal(close.varianceMinor, 0);
        const reviewed = await admin('reconcile shift', `/cashier-shifts/${shift.id}/reconcile`, {data: {
            decision: 'reconcile', note: 'Independently verified synthetic mixed-workload drawer.',
        }});
        assert.equal(reviewed.status, 'reconciled');
        return Number(booking.id);
    })();
    const reports = (async () => {
        for (let i = 0; i < 2; i++) {
            await admin('calendar', `/room-calendar?start=${date}&end=${plusDays(date, 31)}`);
            await admin('guest list', '/guests');
            await admin('billing', '/finance/folios');
            await admin('daily closing', '/finance/business-day');
            await admin('historical report', '/finance/night-audit-reconciliation?date=' + date);
        }
    })();
    const results = await Promise.allSettled([finance, housekeeping, messaging, backgroundReads, reports]);
    const failed = results.find(result => result.status === 'rejected');
    if (failed) throw failed.reason;
    const [booking, task, conversation] = results.map(result => result.value);
    return {hotel, booking, task, conversation, room, clientId, key, recovery, housekeeper: staff.housekeeping.id, manager: staff.admin.id};
}

try {
    const hotels = fixture('setup', {run, password, count: Math.max(...counts)});
    for (const index of ports.keys()) await startWorker(index);
    console.log(JSON.stringify({run, workers: workers.map(({child}) => child.pid), opcache, paceMs, counts, recoverPayment}));
    await connect(hotels.slice(0, Math.max(...counts)));
    for (const count of counts) {
        const samples = [];
        peakInFlight = 0;
        const active = hotels.slice(0, count);
        const phase = [1, 5, 20].indexOf(count);
        const startedAt = new Date().toISOString();
        console.log(JSON.stringify({phase: 'start', activeHotels: count, startedAt}));
        const start = performance.now();
        const result = await Promise.allSettled(active.map(async (property, index) => {
            if (paceMs && index) await delay(index * paceMs);
            return hotelMix(property, phase, samples);
        }));
        const failures = result.filter(item => item.status === 'rejected');
        assert.equal(failures.length, 0, JSON.stringify(failures.slice(0, 3).map(item => String(item.reason))));
        const durationMs = Math.round(performance.now() - start);
        const finishedAt = new Date().toISOString();
        const stays = result.map(item => item.value);
        const netMinor = fixture('verify', stays).reduce((sum, amount) => sum + amount, 0);
        assert.equal(netMinor, count * 112000);
        const denied = await http(0, `/hotels/${active[0].foreignHotel}/finance/folios`,
            {token: active[0].actors.admin.token, status: 404});
        assert.equal(denied, undefined);
        if (recoverPayment) {
            const {booking, recovery} = stays[0];
            console.log(JSON.stringify({booking, ...recovery, replayed: true, revokedSessionStatus: 401,
                modifiedRetryStatus: 409, drawerVarianceMinor: 0}));
            continue;
        }
        const byRoute = Object.fromEntries([...new Set(samples.map(sample => sample.kind))].sort().map(kind =>
            [kind, summary(samples.filter(sample => sample.kind === kind))]));
        console.log(JSON.stringify({hotels: count, independentStaffSessions: count * 3, peakInFlight, startedAt, finishedAt,
            durationMs, overall: summary(samples),
            byRoute, settledDrawers: count, paymentsNetMinor: netMinor, crossHotelStatus: 404}));
    }
} finally {
    try {
        const result = await Promise.allSettled(sessions.map(session => http(session.worker, '/auth/logout', {token: session.token, method: 'POST'})));
        assert.ok(result.every(item => item.status === 'fulfilled'), 'A temporary session could not be revoked.');
    } finally {
        await Promise.all(workers.map(stopWorker));
    }
}
