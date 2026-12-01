# Local performance evidence

Run `QA-20261130-01`, recorded 2026-12-01. The one-hotel HTTP read sample used the synthetic browser environment. The Windows host had an AMD Ryzen 5 5600 with 12 logical processors and 15.9 GiB RAM. Node 22.12.0 sent requests to a single PHP 8.3.11 development-server process on loopback port 8186. PostgreSQL 16.11 ran in the local Docker container. The fixture had one room and one future reservation in the property under test. Total database storage was 15,684,067 bytes, including a second property used for tenancy checks.

With the browser fixture from [local browser setup](QA-LOCAL-BROWSER.md) running, set `FOH_QA_BROWSER_PASSWORD` to its synthetic password and run `node scripts/qa-local-read-mix.mjs` from the backend. The script confirms the exact property, warms each route once, issues 80 timed requests from four client lanes and revokes the temporary bearer token. The timer includes request queuing, the response body, and JSON decoding.

| Read | Requests | Non-200 responses | p50 | p95 | Max |
|---|---:|---:|---:|---:|---:|
| Rooms | 20 | 0 | 262 ms | 329 ms | 368 ms |
| Front desk | 20 | 0 | 250 ms | 277 ms | 336 ms |
| Billing | 20 | 0 | 285 ms | 376 ms | 443 ms |
| Daily Closing | 20 | 0 | 323 ms | 422 ms | 426 ms |
| Overall | 80 | 0 | 275 ms | 376 ms | 443 ms |

The timed sample completed in 5.757 seconds.

## Larger synthetic read fixture

1. Create a separate empty database named `foh_qa_performance` in the local PostgreSQL QA container, listening on loopback port 55432.
2. Set `APP_ENV=testing`, `APP_DEBUG=false`, a dedicated local application key, `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=55432`, `DB_DATABASE=foh_qa_performance`, and the dedicated QA database credentials. Use `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, and `MAIL_MAILER=array`.
3. Run `php artisan migrate --force` with those overrides. Set `FOH_QA_PERFORMANCE_PASSWORD` to a synthetic password of at least 16 characters and run `php scripts/qa-local-read-fixture.php`. The seeder requires the exact local database and refuses existing hotels or users. It creates initial catalogue, booking, folio and clock data through the Laravel database layer for measurement.
4. Start the Laravel development server from `public` using `php -S 127.0.0.1:8187 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php` with the database overrides still set. From the backend root in a separate shell, set the same synthetic password and run `node scripts/qa-local-read-mix.mjs --scale`.

The seeded database has 20 properties, 1,000 rooms, 2,000 reservations and 2,000 folio entries. Each property has 50 rooms, 50 historical stays and 50 arrivals on the measured business date. The database occupied 17,002,979 bytes during the first read run.

| Active hotels | Client lanes | Timed requests | Non-200 responses | Wall time | p50 | p95 | Max |
|---|---:|---:|---:|---:|---:|---:|---:|
| 1 | 4 | 80 | 0 | 9.187 s | 442 ms | 637 ms | 884 ms |
| 5 | 5 | 100 | 0 | 13.646 s | 540 ms | 1,212 ms | 1,943 ms |
| 20 | 20 | 400 | 0 | 46.737 s | 2,197 ms | 2,942 ms | 4,031 ms |

The 5- and 20-hotel samples exceeded the proposed 750 ms p95. PostgreSQL was also running the isolated compatibility suite during the timing. A spot sample during the run showed 49.5 MiB PHP working set and 23% CPU and 265.6 MiB memory for the PostgreSQL container. Run a production-like multi-worker baseline and separate server processing and request queue timings before attributing this result to a route or SQL query. After the read matrix the database reported the same business row counts and folio total of 224,000,000 centavos, with zero remaining access tokens.

All of these samples share one synthetic admin and the development server serializes request handling. Independent staff sessions, writes and worker activity, concurrency integrity checks, systematic resource sampling, and browser page-readiness timings remain open. The samples cannot establish deployed capacity or the release performance threshold.

## Four local workers and Billing query batching

Start three additional development servers on loopback ports 8188, 8189 and 8190 with the same application key and performance database. Run `node scripts/qa-local-read-mix.mjs --scale-pool`. The harness checks all four workers resolve the expected synthetic properties before distributing client lanes among them. Each worker still handles requests serially, and this setup uses direct client routing instead of a production gateway.

| Active hotels | Requests per run | Overall p95 before | Overall p95 after | Billing p95 before | Billing p95 after |
|---|---:|---:|---:|---:|---:|
| 1 | 80 | 278 ms | 241 ms | 287 ms | 255 ms |
| 5 | 100 | 374 ms | 216 ms | 495 ms | 179 ms |
| 20 | 400 | 1,566 ms | 1,161 ms | 1,648 ms | 1,022 ms |

Both runs returned 580 HTTP 200 responses. Timing varies with workstation activity. Regression tests confirm that unrevised Billing accounts use a fixed number of queries between one- and twenty-row pages, foreign amounts are excluded, and revised charges still pass the existing integrity checks. The measured improvement is consistent with removing repeated per-row reads. At 20 hotels the proposed p95 remains unmet. Daily Closing had p95 of 1,331 ms after the change.

## Daily Closing query consolidation

The initial in-process profile recorded 35 database statements for Daily Closing and 12 for a 20-row Billing page. After consolidating the unresolved no-show count and detail query, the Daily Closing controller issued 25 statements on the same Property 01 fixture. SQL time in these spot samples was 63.7 ms before and 48.5 ms after. These counts exclude HTTP middleware.

The four-worker rerun returned 580 HTTP 200 responses. Overall p95 was 134 ms at 1 hotel, 193 ms at 5 hotels, and 596 ms at 20 hotels. At 20 hotels, Daily Closing p95 was 668 ms and Billing p95 was 449 ms. Workstation activity varied between runs. This sample cleared the proposed 750 ms read threshold.

## Mixed operational traffic

Run `node scripts/qa-local-mixed-load.mjs` from the backend after setting the local `DB_USERNAME`, `DB_PASSWORD`, and `FOH_QA_LOCAL_WRITES=isolated-fixture`. On Windows with a PHP batch shim, set `FOH_QA_PHP_BINARY` to the executable returned by `php -r 'echo PHP_BINARY;'`. The harness verifies the named performance database and its twenty synthetic properties. It starts a private loopback pool at port 8192 and above and shuts down its own processes. Synthetic bookings, messages, charges, drawers and tasks remain in the disposable database. Each run selects future booking dates beyond the existing fixture stays. `FOH_QA_MIXED_WORKERS` allows 4, 8 or 12 processes. `FOH_QA_MIXED_OPCACHE=1` enables opcode caching for those processes. Omit positional arguments to run all three sizes or supply one or more of `1`, `5`, and `20`.

Three independently authenticated staff members per active hotel perform five concurrent streams. The mix includes 31-night calendar reads, guest lists, Billing, Daily Closing, historical reconciliation, housekeeping queues, and inboxes. Each property also creates one priced booking and room assignment, submits and independently reconciles a drawer, completes one assigned cleaning task, and sends and reads one message. Booking, payment and message submissions each replay once. Timings include the complete HTTP request and JSON parsing. Account provisioning, sign-in, post-run database checks and sign-out are outside the timed interval.

This Windows workstation used PHP 8.3.11, Node 22.12.0 and PostgreSQL 16.11 in Docker. The pre-run database held 20 properties, 1,000 rooms, 1,000 guests and 2,001 reservation records in 17,519,075 bytes, including the one-property workload smoke run. The four-worker matrix run ID was `903b2319-36fc-4dfb-9932-bd575688683c`.

| Active hotels | Staff sessions | Timed requests | 5xx | Elapsed | p50 | p95 | Max |
|---|---:|---:|---:|---:|---:|---:|---:|
| 1 | 3 | 32 | 0 | 1.986 s | 119 ms | 310 ms | 741 ms |
| 5 | 15 | 160 | 0 | 4.804 s | 532 ms | 785 ms | 943 ms |
| 20 | 60 | 640 | 0 | 17.575 s | 1,978 ms | 2,805 ms | 3,480 ms |

At 20 hotels, calendar p95 was 1,956 ms, Billing 2,076 ms, Daily Closing 2,293 ms and payment posting 2,109 ms. A spot sample during the workload showed PHP worker working sets near 51 MiB, PostgreSQL at 58.33% Docker CPU and 73.72 MiB of Docker-reported memory, two connections to the performance database including the observer, and zero observed lock waits. This sample does not characterize peak connections or the production database profile.

All 26 exercised drawers reconciled to the independent 162,000-centavo count. PostgreSQL verified one idempotency claim and one assigned booking per operation with no overlapping confirmed assignment, one 112,000-centavo charge, one matching net cash receipt and confirmed payment, and one completed task and message per operation. The 26 net receipts totaled 2,912,000 centavos. Every modeled cross-property read returned HTTP 404. The 5- and 20-hotel p95 exceeded the proposed 750 ms threshold with four workers. Route outputs were retained locally in Windows TEMP as `foh-qa-mixed-4w.jsonl`.

### Eight workers and opcode caching

The synchronized run `060a6765-6693-4d78-98b6-6be2b0d0e9b5` used `FOH_QA_MIXED_WORKERS=8` and `FOH_QA_MIXED_OPCACHE=1`. Run `eaf2d175-b448-475e-9ece-e0c74e7c4c52` added `FOH_QA_MIXED_PACE_MS=400`. This option starts each property 400 ms apart and inserts a 400 ms wait before each request in each stream. The wait counts toward elapsed workload time. Request latency starts after the wait. Both runs executed the same 832 requests and verified the same payment, housekeeping and tenant invariants independently.

| Active hotels | Synchronized peak in flight | Synchronized elapsed | Synchronized p95 | Paced peak in flight | Paced elapsed | Paced p95 |
|---|---:|---:|---:|---:|---:|---:|
| 1 | 5 | 1.156 s | 191 ms | 5 | 5.074 s | 194 ms |
| 5 | 25 | 2.704 s | 481 ms | 10 | 6.720 s | 200 ms |
| 20 | 100 | 8.990 s | 1,438 ms | 22 | 12.936 s | 307 ms |

The 20-hotel paced route p95 was 353 ms for Calendar, 262 ms for Billing, 275 ms for Daily Closing, 227 ms for the historical report, and 180 ms for payment posting. The 20-hotel synchronized sample remained above 750 ms. Both matrices had zero 5xx responses and zero unreconciled or duplicated benchmark transactions. After the three matrices and smoke test, the fixture held 2,079 reservations in 18,428,387 bytes, with no remaining API access tokens. The local logs are `foh-qa-mixed-8w-opcache.jsonl` and `foh-qa-mixed-8w-paced.jsonl` in Windows TEMP.

A 20-hotel synchronized run with 12 opcode-cached workers, `9ffd01c5-18f8-4de2-872f-d09935b5f66d`, completed 640 requests in 9.735 seconds with 100 peak in flight, p50 1,027 ms, p95 1,739 ms, and no 5xx responses. The measured p95 was higher than with eight workers in this sample. All integrity checks passed again. The final database contained 2,099 reservations, including 99 new benchmark stays with 99 receipts and 99 reconciled drawers, occupied 18,674,147 bytes, and had zero remaining API access tokens. The additional log is `foh-qa-mixed-12w-opcache.jsonl` in Windows TEMP.

### SQL timing spot check

In a separate process, the Laravel HTTP kernel was invoked for the authenticated manager of Property 01 on the same database with `DB::listen` recording statement timings. The second pass through the five read routes measured the following results, including middleware and response serialization and excluding network and queuing. The first calendar request in an earlier process took 3,121 ms despite 39 ms of SQL time. A subsequent two-pass probe measured 122 ms on the first calendar request and 24 ms on the second.

| Route | Statements | Cumulative SQL | Slowest statement | Kernel request time |
|---|---:|---:|---:|---:|
| Calendar | 11 | 19.42 ms | 2.47 ms | 23.86 ms |
| Guest list | 5 | 7.55 ms | 1.58 ms | 10.03 ms |
| Billing | 15 | 24.30 ms | 2.48 ms | 27.48 ms |
| Daily Closing | 28 | 46.46 ms | 2.84 ms | 50.72 ms |
| Historical report | 40 | 65.45 ms | 2.87 ms | 74.51 ms |

The tested property has 50 rooms and 50 guests. Timings are spot measurements at that size. Large property histories remain open. [Readiness lock benchmark](QA-DATABASE-CONCURRENCY.md)

## Production-build browser readiness

Build the frontend with `VITE_DATA_SOURCE=api`, `VITE_AUTH_MODE=cookie`, and `VITE_API_URL=http://127.0.0.1:8204/api/v1`. Serve the resulting bundle with Vite Preview on `127.0.0.1:5191`. The local Laravel API listens on `127.0.0.1:8204`, uses database-backed cookie sessions, and accepts the preview origin. It uses `foh_qa_performance` with PostgreSQL 16.11 and one opcode-cached PHP development-server process. Use a dedicated synthetic admin member of `QA Load Property 01` and set `FOH_QA_PAGE_EMAIL`, `FOH_QA_PAGE_PASSWORD`, and `FOH_QA_PAGE_HOTEL`. Set `PMS_STAGING_URL=http://127.0.0.1:5191` and `PMS_STAGING_READ_ONLY=1`, then run `npx.cmd playwright test --config=playwright.staging.config.ts local-workspace-readiness`.

Chromium performed hard navigations at 390px and 1440px. Timing starts at navigation and ends when the real API response has finished and page-specific content is visible. The ready conditions are an arrival guest, a room in the calendar, an actionable folio link, the opening cash field, and the current business date. Local Playwright routing restricts requests to the intended API origin and disables the browser cache. The API milestone includes document load, bundle execution, cookie session bootstrap and body download. It is distinct from the route-only timings in the HTTP benchmark. The build produced a 1,614.58 kB main JavaScript bundle and a 631.43 kB main stylesheet, or 428.26 and 98.83 kB gzip respectively.

| Workspace | 390px median / max | 1440px median / max |
|---|---:|---:|
| Front Desk | 1,432 / 2,185 ms | 907 / 1,929 ms |
| Room Calendar | 1,512 / 2,030 ms | 1,368 / 2,189 ms |
| Guest Billing | 991 / 1,392 ms | 1,191 / 1,292 ms |
| Cashier Shifts | 1,391 / 2,044 ms | 1,462 / 2,369 ms |
| Daily Closing | 1,946 / 1,972 ms | 2,673 / 3,085 ms |

The idle run passed three navigations per workspace and viewport, for 30 observations. One 1440px Daily Closing sample reached 3.085 seconds against the proposed approximately three-second target. The API milestone in that sample was 3.064 seconds. Three observations per condition support a spot comparison. The log is `foh-qa-workspace-readiness-idle.log` in Windows TEMP.

Repeat with `FOH_QA_PAGE_SHORT_SAMPLE=1` after the mixed harness emits its `phase:start` marker for 20 hotels. Run `node scripts/qa-local-mixed-load.mjs 20` with eight opcode-cached workers and `FOH_QA_MIXED_PACE_MS=1000`. The read-only browser API and workload pool share the same PostgreSQL database. Compare the browser navigation timestamps to the workload's `startedAt` and `finishedAt` fields to verify actual overlap.

The loaded spot run on frontend `228a0a9` recorded the following timings. All ten browser navigations started and finished inside the timed workload window of `09:59:21.156` through `09:59:51.231` UTC on 2026-12-01. It used one navigation per workspace and viewport. The background workload completed 640 requests with 13 peak in flight, p95 273 ms, zero 5xx, and 20 reconciled drawers. Properties start one second apart, so the browser sample covers an early portion of the staggered workload.

| Workspace | 390px ready | 1440px ready |
|---|---:|---:|
| Front Desk | 1,595 ms | 956 ms |
| Room Calendar | 838 ms | 875 ms |
| Guest Billing | 493 ms | 526 ms |
| Cashier Shifts | 654 ms | 659 ms |
| Daily Closing | 945 ms | 1,214 ms |

The loaded run measured 493–1,595 ms on this loopback setup. The small idle and loaded samples represent different workstation conditions. Burst performance, browser network variation and broader journeys remain open. Logs are `foh-qa-workspace-readiness-load.log` and `foh-qa-workspace-overlap-load.jsonl` in Windows TEMP.

## Background push worker throughput

Use the isolated PostgreSQL fixture with the same connection settings as the mixed harness, `APP_ENV=testing`, `FOH_QA_LOCAL_WRITES=isolated-fixture`, and `PMS_PUSH_ENABLED=false`. Run `php scripts/qa-local-push-worker.php`. The script requires the named performance database, its 20 synthetic properties, and no registered devices. It uses an in-process PSR-18 provider that only accepts the fixture's exact synthetic destinations and topics. This still exercises the real Web Push encryption and `pms:push-deliver` command, including discovery, per-recipient authorization, duplicate suppression and queue updates. Provider responses stay inside the process.

The script creates two synthetic devices at each property and a total of 406 intended deliveries. Property 01 has 102 deliveries so its work exceeds the command's 100-item batch. Other properties each have 16. Setup commits before worker timing and the script removes only the synthetic rows it created. To coordinate with concurrent load, set `FOH_QA_PUSH_FOREGROUND_LOG` to a fresh local log path. Wait for the worker's `fixtures_committed` marker, then start `node scripts/qa-local-mixed-load.mjs 20`. Tee its output to the foreground log. The worker starts after the load's 20-hotel phase marker. Keep push disabled in the API worker processes.

The first overlap attempt held fixture inserts open throughout the worker run. The PostgreSQL foreign-key locks caused artificial foreground contention and produced a 13.3-second p95. That result was discarded. With setup committed before worker timing, the same workload completed all 640 foreground requests at 336 ms p95, though setup still overlapped some early foreground requests. The final coordination starts foreground activity after setup completes. A Windows PowerShell log encoding mismatch in the first coordinated attempt delayed the worker until after the foreground run. The script now reads both UTF-8 and PowerShell's UTF-16LE output, and the retest uses fresh log paths.

The test seeds one claimed row, advances the synthetic clock beyond its lease, and returns a 429 with `Retry-After: 300` on its first provider attempt. It verifies that the worker drains the next batch without sending that row early, then retries at the specified deadline and stops sending once all deliveries are complete. This is an internal worker measurement with synthetic time and a provider double. Live provider timings, production scheduling and device delivery remain external checks.

Discovery previously read the full hotel-wide feed even when every eligible administrator had opted out of it. The regression counted 16 reservation queries in a single property with private-only preferences. Discovery now skips that feed for such batches. The same test counts zero reservation queries, finds the private delivery, and verifies that enabling new-booking alerts resumes hotel-wide discovery.

The discovery, transport, delivery queue and readiness suite passed 14 tests and 84 assertions on each of SQLite, PostgreSQL 16, and MySQL 8.4.

| Timed worker phase | Cumulative provider attempts | Cumulative unique deliveries | Before change | After change |
|---|---:|---:|---:|---:|
| Recover lease and claim initial batch | 404 | 403 | 12.515 s | 9.195 s |
| Drain overflow without an early retry | 406 | 405 | 2.753 s | 0.734 s |
| Retry at the provider deadline | 407 | 406 | 2.430 s | 0.723 s |
| Rediscover completed work | 407 | 406 | 2.432 s | 0.668 s |

These are spot measurements under paced foreground traffic. Exactly 406 intended device-topic pairs were delivered across the four phases, and only the mocked 429 generated an additional send. All 407 requests used encrypted envelopes for their fixture recipients. The first optimized pass processed about 44 provider attempts per second. In the corrected coordinated run `7b9b23754ded9bb2`, all four worker invocations overlapped the foreground window `10:12:02.485` through `10:12:32.633` UTC. The foreground made 640 requests at 204 ms p95 and 260 ms maximum, with zero 5xx, 20 reconciled drawers and HTTP 404 for the foreign-property read. PostgreSQL confirmed zero remaining test subscriptions, endpoint owners, queue rows, recipients and conversations after cleanup. Local logs are `foh-qa-push-final-under-load.jsonl` and `foh-qa-push-final-overlap-load.jsonl` in Windows TEMP.
