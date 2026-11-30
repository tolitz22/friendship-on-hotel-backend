import {performance} from 'node:perf_hooks';

const mode = process.argv[2];
if (mode && !['--scale', '--scale-pool'].includes(mode)) {
    throw new Error('Use no flag, --scale, or --scale-pool.');
}
const scale = Boolean(mode);
const ports = mode === '--scale-pool' ? [8187, 8188, 8189, 8190] : [scale ? 8187 : 8186];
const servers = ports.map(port => 'http://127.0.0.1:' + port + '/api/v1');
const root = servers[0];
const requestsPerWorker = 20;

async function request(path, options = {}, server = root) {
    const start = performance.now();
    const response = await fetch(server + path, {
        redirect: 'error',
        signal: AbortSignal.timeout(10000),
        ...options,
        headers: {Accept: 'application/json', ...options.headers},
    });
    const body = await response.json();

    return {status: response.status, body, duration: performance.now() - start};
}

function summarize(samples) {
    const times = samples.map(sample => sample.duration).sort((a, b) => a - b);
    const percentile = fraction => Math.round(times[Math.ceil(times.length * fraction) - 1]);

    return {
        requests: samples.length,
        non200: samples.filter(sample => sample.status !== 200).length,
        p50Ms: percentile(0.5),
        p95Ms: percentile(0.95),
        maxMs: percentile(1),
    };
}

const passwordVariable = scale ? 'FOH_QA_PERFORMANCE_PASSWORD' : 'FOH_QA_BROWSER_PASSWORD';
const password = process.env[passwordVariable];
if (!password) throw new Error('Set ' + passwordVariable + ' for the synthetic loopback account.');
const login = await request('/auth/login', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({email: scale ? 'qa-load@example.test' : 'qa-a@example.test', password}),
});
if (login.status !== 200 || !login.body.data?.token) {
    throw new Error('Unable to sign in to the disposable local fixture.');
}
const headers = {Authorization: 'Bearer ' + login.body.data.token};

async function sample(hotels, date) {
    const parallel = Math.max(4, hotels.length);
    const routes = [
        ['rooms', '/rooms'],
        ['front desk', '/front-desk/manifest?date=' + date + '&kind=arrivals'],
        ['billing', '/finance/folios'],
        ['daily closing', '/finance/business-day'],
    ];
    for (const property of hotels) {
        for (const [, path] of routes) {
            const warmup = await request('/hotels/' + property.id + path, {headers});
            if (warmup.status !== 200) throw new Error('Warmup failed for ' + path + ' with HTTP ' + warmup.status);
        }
    }

    const start = performance.now();
    const workers = Array.from({length: parallel}, async (_, worker) => {
        const samples = [];
        const hotel = '/hotels/' + hotels[worker % hotels.length].id;
        const server = servers[worker % servers.length];
        for (let i = 0; i < requestsPerWorker; i++) {
            const [route, path] = routes[(i + worker) % routes.length];
            const {status, duration} = await request(hotel + path, {headers}, server);
            samples.push({route, status, duration});
        }

        return samples;
    });
    const samples = (await Promise.all(workers)).flat();
    const wallMs = Math.round(performance.now() - start);
    const totals = summarize(samples);
    const byRoute = Object.fromEntries(routes.map(([route]) => [
        route, summarize(samples.filter(sample => sample.route === route)),
    ]));
    console.log(JSON.stringify({hotels: hotels.length, servers: servers.length, parallel, requestsPerWorker, wallMs, totals, byRoute}, null, 2));
    if (totals.non200) process.exitCode = 1;
}

try {
    const property = await request('/auth/me', {headers});
    const hotels = [...(property.body.data?.hotels ?? [])].sort((a, b) => a.name.localeCompare(b.name));
    const expected = scale
        ? Array.from({length: 20}, (_, index) => 'QA Load Property ' + String(index + 1).padStart(2, '0'))
        : ['QA-20261130-01 Property A'];
    if (property.status !== 200 || JSON.stringify(hotels.map(hotel => hotel.name)) !== JSON.stringify(expected)
        || !hotels.every(hotel => /^\d+$/.test(String(hotel.id)))) {
        throw new Error('Unexpected QA fixture properties.');
    }
    for (const server of servers.slice(1)) {
        const peer = await request('/auth/me', {headers}, server);
        const peerNames = (peer.body.data?.hotels ?? []).map(hotel => hotel.name).sort((a, b) => a.localeCompare(b));
        if (peer.status !== 200 || JSON.stringify(peerNames) !== JSON.stringify(expected)) {
            throw new Error('Unexpected QA fixture on ' + server);
        }
    }
    const day = await request('/hotels/' + hotels[0].id + '/finance/business-day', {headers});
    const date = day.body.data?.businessDate;
    if (day.status !== 200 || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
        throw new Error('Expected an initialized business date for the QA fixture.');
    }
    for (const count of scale ? [1, 5, 20] : [1]) {
        await sample(hotels.slice(0, count), date);
    }
} finally {
    const logout = await request('/auth/logout', {method: 'POST', headers});
    if (logout.status !== 200) throw new Error('The temporary bearer session could not be revoked.');
}
