import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {createServer} from 'node:http';
import {realpathSync} from 'node:fs';
import {setTimeout as delay} from 'node:timers/promises';

const host = '127.0.0.1';
assert.equal(process.env.FOH_QA_WEEK_HTTP_RECOVERY, '1');
assert.equal(process.env.FOH_QA_LOCAL_WRITES, 'isolated-fixture');
const chunks = [];
for await (const chunk of process.stdin) chunks.push(chunk);
const {path, payment, oldToken, credentials, php} = JSON.parse(Buffer.concat(chunks));
assert.match(path, /^\/api\/v1\/hotels\/\d+\/cashier-shifts\/\d+\/bookings\/\d+\/cash-receipts$/);

async function bind(server) {
    server.listen(0, host);
    await once(server, 'listening');
    return server.address().port;
}

async function close(server) {
    server.closeAllConnections();
    await new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve()));
}

const reservation = createServer();
const port = await bind(reservation);
await close(reservation);
const origin = `http://${host}:${port}`;
let worker;

async function startWorker(instant) {
    const child = spawn(php, ['-S', `${host}:${port}`, '-t', realpathSync('public'), 'scripts/qa-week-http-router.php'], {
        env: {...process.env, FOH_QA_WEEK_HTTP_INSTANT: instant},
        stdio: 'ignore',
    });
    worker = {child, stopped: once(child, 'exit')};
    for (let attempt = 0; attempt < 40; attempt++) {
        assert.equal(child.exitCode, null, 'The local PHP worker exited during startup.');
        const health = await fetch(origin + '/api/v1/health', {signal: AbortSignal.timeout(1000)}).catch(() => null);
        if (health?.ok) return child.pid;
        await delay(150);
    }
    throw new Error('The local PHP worker did not become ready.');
}

async function stopWorker() {
    if (!worker) return;
    worker.child.kill();
    await worker.stopped;
    worker = undefined;
}

function post(url, data, token) {
    const headers = {Accept: 'application/json', 'Content-Type': 'application/json'};
    if (token) headers.Authorization = `Bearer ${token}`;
    return fetch(url, {method: 'POST', headers, body: JSON.stringify(data), signal: AbortSignal.timeout(15000), redirect: 'error'});
}

async function request(route, data, token, status) {
    const response = await post(origin + route, data, token);
    assert.equal(response.status, status, `${route} returned HTTP ${response.status}`);
    return (await response.json()).data;
}

try {
    const oldPid = await startWorker('2026-12-06T10:00:00+08:00');
    const committed = Promise.withResolvers();
    const proxy = createServer(async (incoming, response) => {
        try {
            assert.equal(incoming.method, 'POST');
            assert.equal(incoming.url, '/receipt');
            assert.ok(incoming.headers.authorization === `Bearer ${oldToken}`);
            const received = [];
            for await (const fragment of incoming) received.push(fragment);
            committed.resolve(await request(path, JSON.parse(Buffer.concat(received)), oldToken, 201));
        } catch (error) {
            committed.reject(error);
        } finally {
            response.destroy();
        }
    });
    const proxyPort = await bind(proxy);
    let original;
    try {
        [original] = await Promise.all([
            committed.promise,
            assert.rejects(post(`http://${host}:${proxyPort}/receipt`, payment, oldToken), error => error.cause?.code === 'UND_ERR_SOCKET'),
        ]);
    } finally {
        await close(proxy);
    }

    await stopWorker();
    const newPid = await startWorker('2026-12-06T10:02:00+08:00');
    assert.notEqual(newPid, oldPid);
    await request(path, payment, oldToken, 401);
    const {token} = await request('/api/v1/auth/login', credentials, undefined, 200);
    const replay = await request(path, payment, token, 200);
    assert.equal(replay.paymentId, original.paymentId);
    assert.equal(replay.replayed, true);
    await request('/api/v1/auth/logout', {}, token, 200);
    await request(path, payment, token, 401);
    console.log(JSON.stringify({oldPid, newPid, paymentId: replay.paymentId, statuses: [201, 401, 200, 200, 200, 401]}));
} finally {
    await stopWorker();
}
