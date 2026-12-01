import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes, randomUUID, createHash } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { setTimeout as delay } from 'node:timers/promises';

const database = 'foh_qa_browser';
const phpBinary = process.env.FOH_QA_PHP_BINARY || 'php';
const host = '127.0.0.1';
const port = 8191;
const root = `http://${host}:${port}/api/v1`;
const propertyNames = ['QA-20261130-01 Property A', 'QA-20261130-01 Property B'];
const roles = ['sender', 'recipient', 'outsider'];
const run = process.env.FOH_QA_MESSAGE_RUN || randomUUID();
const password = process.env.FOH_QA_MESSAGE_PASSWORD || 'QA!' + randomBytes(24).toString('hex');
assert.equal(process.env.FOH_QA_LOCAL_WRITES, 'isolated-fixture', 'Enable writes only for the disposable QA hotel fixture.');
assert.ok(process.env.DB_USERNAME && process.env.DB_PASSWORD, 'Set the local PostgreSQL QA credentials.');
assert.match(run, /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/);

const env = {
    ...process.env,
    APP_ENV: 'testing', APP_DEBUG: 'false', APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    DB_URL: '', DB_CONNECTION: 'pgsql', DB_HOST: host, DB_PORT: '55432', DB_DATABASE: database,
    MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync', LOG_CHANNEL: 'null', CACHE_STORE: 'array',
    SESSION_DRIVER: 'array', STAFF_REALTIME_ENABLED: 'false', PMS_PUSH_ENABLED: 'false',
    FOH_QA_RUN: run, FOH_QA_MESSAGE_PASSWORD: password,
};

function fixture(php) {
    const result = spawnSync(phpBinary, {env, encoding: 'utf8', input: `<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
try {
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    if (! app()->environment('testing') || config('staff_messaging.realtime.enabled') || config('push.enabled')
        || config('database.default') !== 'pgsql' || config('database.connections.pgsql.host') !== '127.0.0.1'
        || (string) config('database.connections.pgsql.port') !== '55432'
        || Illuminate\\Support\\Facades\\DB::selectOne('SELECT current_database() AS name')->name !== 'foh_qa_browser') {
        throw new RuntimeException('Expected isolated PostgreSQL fixture with outbound delivery disabled.');
    }
    $hotels = App\\Models\\Hotel::whereIn('name', ${JSON.stringify(propertyNames)})
        ->orderBy('name')->get();
    if ($hotels->pluck('name')->all() !== ${JSON.stringify(propertyNames)}) {
        throw new RuntimeException('Expected both synthetic QA hotels.');
    }
    ${php}
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.PHP_EOL);
    exit(1);
}
`});
    assert.equal(result.status, 0, `Fixture command failed (${result.stderr.trim() || result.error?.code || 'unknown'}).`);
    return JSON.parse(result.stdout);
}

const portCheck = createServer().listen(port, host);
await once(portCheck, 'listening');
await new Promise((resolve, reject) => portCheck.close(error => error ? reject(error) : resolve()));

const accounts = fixture(`
    $users = Illuminate\\Support\\Facades\\DB::transaction(function () use ($hotels) {
        $result = [];
        foreach (['sender' => [0, 'admin'], 'recipient' => [0, 'front_desk'], 'outsider' => [1, 'admin']] as $name => [$property, $role]) {
            $user = App\\Models\\User::create([
                'name' => 'QA attachment '.$name, 'email' => getenv('FOH_QA_RUN').'-'.$name.'@example.test',
                'password' => getenv('FOH_QA_MESSAGE_PASSWORD'), 'is_active' => true, 'must_change_password' => false,
            ]);
            $hotel = $hotels[$property];
            $hotel->memberships()->create(['user_id' => $user->id, 'role' => $role, 'is_active' => true]);
            $result[$name] = ['email' => $user->email, 'id' => $user->id, 'hotel' => $hotel->id];
        }
        return $result;
    });
    echo json_encode($users, JSON_THROW_ON_ERROR);
`);

let server;
let serverClosed;
const tokens = {};

function serverStart() {
    server = spawn(phpBinary, ['-S', `${host}:${port}`, '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
        {cwd: 'public', env, stdio: 'ignore'});
    serverClosed = once(server, 'exit');
}

async function serverReady() {
    for (let attempt = 0; attempt < 40; attempt++) {
        assert.equal(server.exitCode, null, 'The dedicated PHP process exited early.');
        const response = await fetch(root + '/health', {signal: AbortSignal.timeout(1500)}).catch(() => null);
        if (response?.ok) return;
        await delay(250);
    }
    throw new Error('The dedicated QA health route did not start.');
}

async function serverStop() {
    if (!server) return;
    server.kill();
    await serverClosed;
    server = null;
}

async function request(path, {as, data, method = data === undefined ? 'GET' : 'POST', status = 200} = {}) {
    const headers = {Accept: 'application/json'};
    if (as) headers.Authorization = 'Bearer ' + tokens[as];
    if (data !== undefined) headers['Content-Type'] = 'application/json';
    const response = await fetch(root + path, {
        method, headers, body: data === undefined ? undefined : JSON.stringify(data),
        redirect: 'error', signal: AbortSignal.timeout(5000),
    });
    assert.equal(response.status, status, `${method} ${path} as ${as ?? 'guest'}`);
    return response;
}

try {
    serverStart();
    await serverReady();
    for (const role of roles) {
        const login = await request('/auth/login', {data: {email: accounts[role].email, password}});
        tokens[role] = (await login.json()).data.token;
        const profile = (await (await request('/auth/me', {as: role})).json()).data;
        const property = role === 'outsider' ? 1 : 0;
        assert.deepEqual(profile.hotels.map(hotel => hotel.name), [propertyNames[property]]);
        assert.equal(Number(profile.hotels[0].id), accounts[role].hotel);
    }

    const inbox = `/hotels/${accounts.sender.hotel}/staff-messaging/conversations`;
    const created = await request(inbox, {as: 'sender', data: {member_ids: [accounts.recipient.id]}});
    const conversation = (await created.json()).data.id;
    const thread = `${inbox}/${conversation}`;
    const bytes = Buffer.from(`%PDF-1.4\n% Synthetic local QA attachment ${run}\n%%EOF\n`);
    const packet = {body: 'Synthetic attachment recovery drill', client_id: randomUUID(),
        attachment: {filename: 'qa-recovery.pdf', content: bytes.toString('base64')}};
    const sent = await request(thread + '/messages', {as: 'sender', data: packet});
    const message = (await sent.json()).data.id;
    const before = await request(inbox, {as: 'recipient'});
    const conversations = (await before.json()).data;
    assert.equal(conversations[0].id, conversation);
    assert.equal(conversations[0].unread, 1);
    const originalPid = server.pid;
    await serverStop();
    serverStart();
    await serverReady();
    assert.notEqual(server.pid, originalPid);

    const retry = await request(thread + '/messages', {as: 'sender', data: packet});
    assert.equal((await retry.json()).data.id, message);
    const history = (await (await request(thread, {as: 'recipient'})).json()).data;
    assert.equal(history.length, 1);
    const attachment = history[0].attachment;
    assert.deepEqual(Object.keys(attachment).sort(), ['filename', 'id', 'message_id', 'mime', 'size']);
    assert.equal(attachment.filename, 'qa-recovery.pdf');
    const download = `${thread}/attachments/${attachment.id}`;
    const stored = await request(download, {as: 'recipient'});
    assert.match(stored.headers.get('cache-control'), /no-store/);
    assert.equal(stored.headers.get('content-disposition'), 'attachment; filename="qa-recovery.pdf"');
    assert.deepEqual(Buffer.from(await stored.arrayBuffer()), bytes);
    await request(download, {as: 'outsider', status: 404});
    await request(download.replace(`/hotels/${accounts.sender.hotel}/`, `/hotels/${accounts.outsider.hotel}/`),
        {as: 'outsider', status: 404});
    await request(download, {status: 401});
    await request(thread + '/read', {as: 'recipient', data: {message_id: message}});
    const after = (await (await request(inbox, {as: 'recipient'})).json()).data;
    assert.equal(after.find(entry => entry.id === conversation).unread, 0);
    const attachmentRows = fixture(`
        echo json_encode(Illuminate\\Support\\Facades\\DB::table('staff_message_attachments')
            ->where('message_id', ${Number(message)})->count(), JSON_THROW_ON_ERROR);
    `);
    assert.equal(attachmentRows, 1);
    console.log(JSON.stringify({run, conversation, message, attachment: attachment.id, originalPid, restartedPid: server.pid,
        attachmentRows, sha256: createHash('sha256').update(bytes).digest('hex'), denied: [404, 404, 401], unread: [1, 0]}));
} finally {
    try {
        for (const role of Object.keys(tokens)) await request('/auth/logout', {as: role, method: 'POST'});
    } finally {
        await serverStop();
    }
}
