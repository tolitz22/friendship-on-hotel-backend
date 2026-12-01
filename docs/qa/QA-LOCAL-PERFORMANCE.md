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

The four-worker rerun returned 580 HTTP 200 responses. Overall p95 was 134 ms at 1 hotel, 193 ms at 5 hotels, and 596 ms at 20 hotels. At 20 hotels, Daily Closing p95 was 668 ms and Billing p95 was 449 ms. Workstation activity varied between runs. This sample cleared the proposed 750 ms read threshold. The mixed-operation and independent staff-session benchmark remains open.
