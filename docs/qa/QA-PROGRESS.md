# QA progress

- Run ID: `QA-20261130-01`
- Started: 2026-11-30 (Asia/Singapore)
- Master specification: `FRIENDSHIP-ON-HOTEL-PMS-GO-LIVE-QA.md`
- Current phase: QA-17 passed for supported local workflows. Browser acceptance, broader financial integrity and performance gates remain active.
- Backend candidate at start: `6c8a6ef95b8718a186e941014ed9a7f89ef560a7`
- Frontend candidate at start: `2dc8285` (full SHA recorded before release decision)
- Verified frontend baseline commit on local main: `0f190067d30e2db40c321130f7a7f9e66a2d312d`
- Verified backend baseline commit on local main: `73143fe`
- Initial worktree: backend had only the supplied untracked master specification; frontend was clean.

## Environment

| Component | Observed |
|---|---|
| PHP | 8.3.11 |
| Composer | 2.7.1 |
| Laravel | 12.72.0 |
| Node | 22.12.0 |
| npm | 10.9.0 |
| PostgreSQL | Docker PostgreSQL 16.11, `foh-qa-pg16`, loopback port 55432 |
| MySQL | Docker MySQL 8.4.13, `foh-qa-mysql84`, loopback port 53306 |
| SQLite | PHP PDO extension available; PHPUnit uses `:memory:` |

## Commands and results

| Command | Result |
|---|---|
| `php artisan test` | PASS on SQLite, 755 passed and 7,306 assertions. One opt-in real-engine case skipped and separately passed on both engines. One Windows symlink-permission warning. |
| PHP `-l` over app/routes/database/tests | PASS, 548 files checked |
| `vendor/bin/pint --test` | FAIL, existing formatting and line-ending drift. Reviewed CI definitions use syntax lint. |
| `composer audit --locked` | Initially five Symfony advisories. PASS after compatible lockfile update. |
| `npm run typecheck`, `npm run test`, `npm run build` | PASS, 94 files and 430 tests. Main bundle 1,614.58 kB minified and 428.26 kB gzip. |
| `npm audit --audit-level=high` | Initially three Vitest-chain advisories. PASS after Vitest upgrade, zero vulnerabilities reported. |
| `npm run test:e2e` | PASS after browser installation and fixes, 128 passed and 54 intentional project/viewport skips. Mock or intercepted API fixtures. |
| `npm run test:e2e:staging -- local-cookie-session` | PASS on 2026-12-01, one desktop Chromium case against real local Laravel/PostgreSQL. CSRF 204, login and restored profile 200, unrelated property 404, post-logout profile 401. Observed no sign-in render during refresh. |
| `php artisan migrate` | PASS on both verified loopback QA engines. |
| `FINANCE_REAL_DB_LOCK_TESTS=1 php artisan test tests/Feature/FinancialRealDatabaseConcurrencyTest.php` | PASS on each engine, one test and two assertions per engine. Broader operation races remain open. |
| Isolated full engine baselines | PASS. The initial shared-schema runs failed where minimal-schema tests tried to drop migrated tables with dependents. PostgreSQL completed all 148 files with the per-file wipe pattern from `scripts/run-isolated-db-tests.sh`. MySQL ran the migrated tests together and the nine schema-changing files individually. Each baseline returned 755 passes and 7,306 assertions, one opt-in skip exercised separately, and one Windows symlink warning. Both baselines began before later QA additions. |
| Targeted backend operational regressions | PASS, 46 tests and 579 assertions covering cashier variance, early check-in guard, transfer, cash checkout, financial diagnostics and cookie authorization. |
| Local fixture onboarding and booking | PASS for catalogue setup, business date initialization, and first future priced reservation. Both the API and independent PostgreSQL count/subtotal agree. Remaining QA-03 and QA-04 scenarios are open. |
| SQLite baseline rerun after the initial seven-day test | PASS, 756 passed and 7,433 assertions. One opt-in skip and one Windows symlink warning. The expanded seven-day test passed separately with 179 assertions. |
| Local real mobile cashier | PASS for the 390px balanced drawer flow on frontend `3762dfd`. Browser and PostgreSQL agreed on 51,234 centavos and zero variance. |
| CI race matrix | PASS, 29 commands on each of PostgreSQL 16.11 and MySQL 8.4.13 after correcting probe failure exit codes. Covers repeat cash payments and checkout, overlapping payment and checkout, competing cleaning and inspections, and opted-in check-in against room-impact maintenance. [Race results](QA-DATABASE-CONCURRENCY.md) |
| MySQL compatibility baseline | PASS, 755 tests and 7,306 assertions, one separately exercised opt-in skip, and one Windows symlink warning. The migrated group and all nine isolated files returned exit 0. This baseline began before the seven-day test was added. |
| Settlement-enabled engine suite | PASS on both engines, 10 tests and 59 assertions per engine under `FINANCE_ENABLE_VERIFIED_SETTLEMENT=true`. |
| Real browser six-width layout | PASS for Front Desk, Guest Billing, Cashier Shifts and Daily Closing at 360, 390, 430, 768, 1024 and 1440px on frontend `3580a09`. |
| Expanded seven-day API walkthrough | PASS on SQLite, PostgreSQL and MySQL for 261 assertions. Adds partial group arrival and departure, and unpaid priced cancellation. The full scenario remains open. |
| Local read performance | 580 requests with zero non-200 responses across 1, 5 and 20 active hotels. The 5- and 20-hotel p95 exceeded the proposed threshold on the single-worker development server. See [local performance](QA-LOCAL-PERFORMANCE.md). |
| Four-worker Billing fix | PASS for 13 targeted tests and 41 assertions per test invocation and for the two real browser smoke cases. Four-worker overall p95 for 20 hotels improved from 1,566 ms to 1,161 ms. The proposed 750 ms remains unmet at that load. |
| Billing commit full SQLite rerun | PASS with 758 tests and 7,577 assertions, the separately exercised opt-in skip, and the known Windows symlink warning. This run preceded the Daily Closing change. |
| Daily Closing read optimization | No-show list cap, exact count and single correction lookup verified on SQLite, PostgreSQL and MySQL. The broader SQLite no-show and close regression passed 125 tests and 2,032 assertions. Direct controller SQL count fell from 35 to 25. |
| Latest read sample | 580 HTTP 200 responses, p95 596 ms overall and 668 ms for Daily Closing at 20 hotels. Mixed traffic remains open. |
| Early arrival in seven-day fixture | PASS, 279 assertions on each of SQLite, PostgreSQL and MySQL. Priced early arrival required a reviewed extra night before check-in. |
| Full SQLite rerun after the Daily Closing change | PASS with 759 tests and 7,605 assertions, one real-engine-only skip verified separately and one Windows symlink warning. This run preceded the seven-day deposit and no-show extension. |
| Seven-day deposit and no-show extension | PASS, 345 assertions on each of SQLite, PostgreSQL and MySQL. Covers future deposit evidence, staged no-show fee and deposit recognition, allocation, external refund evidence and independent journal totals. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md) |
| Messaging, attachment and push regression | PASS, 54 tests and 762 assertions on SQLite. Covers tenant and recipient scoping, attachment validation and private downloads, idempotency and unread counts, device eligibility, mocked encrypted transport, abandoned leases, retry timing and scoped pruning. |
| Push CLI with delivery disabled | On loopback PostgreSQL `foh_qa_browser`, `pms:push-check --scan` sampled two synthetic hotels, one hotel alert and zero eligible devices. It exited 1 with the two expected invalid-key codes. `pms:push-deliver` and `pms:push-prune` exited 0 with delivery disabled. No external push was sent. |
| Latest PHP syntax rerun | PASS, 560 PHP files under `app`, `routes`, `database`, `tests` and `scripts`. |
| Local messaging and attachment recovery | PASS, exact download after a separate Laravel process restart, one persisted row on replay, cross-hotel 404 and anonymous 401. Independent Chromium sessions also verified a committed message retry, offline recipient recovery, alert, read status and PDF download at 390px. [Local recovery evidence](QA-LOCAL-BROWSER.md) |
| Messaging browser regression with controlled provider | PASS, 22 cases across desktop and mobile Chromium. Covers private socket authorization, simulated heartbeat failure and reconnect, polling fallback, announcements, uploads, retry and role-scoped actions. |
| Reporting regression | PASS, 37 tests and 295 assertions on SQLite. Covers half-open demand dates, independent occupancy coverage, tax export scoping, open and closed accounting dates, revenue reversals, and housekeeping counts. Full report acceptance remains open. |
| Seven-day historical reconciliation | PASS, 453 assertions on each of SQLite, PostgreSQL 16.11 and MySQL 8.4.13. Every closed report matched independent counts and totals after the final rollover. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md) |
| Independent-session mixed traffic | 3,136 timed requests across three matrices and a 20-hotel retest, no 5xx responses. The 20-hotel paced p95 was 307 ms. Synchronized burst p95 stayed above 750 ms in all three pool configurations. PostgreSQL independently reconciled every measured cash receipt and assignment. [Mixed traffic evidence](QA-LOCAL-PERFORMANCE.md) |
| Forced readiness interleavings | PASS on PostgreSQL and MySQL. Holdings for maintenance, housekeeping, policy opt-in, inventory blocks and turnover blocked competing check-ins or inspections at the hotel-row lock. Fresh retries rejected the committed blockers. [Concurrency evidence](QA-DATABASE-CONCURRENCY.md) |
| Seven-day corrections, expiry recovery and week totals | PASS, 531 assertions on each of SQLite, PostgreSQL and MySQL. Verifies seven drawers, thirteen journals, audited void, provisional discount, expense correction and return, and payment replay after bearer expiry. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md) |
| Local attachment restore | PASS, six restored attachment hashes matched, authorized download returned the same bytes and a different property was denied. [Recovery evidence](BACKUP-AND-RECOVERY.md) |
| Real HTTP payment interruption and restart | PASS on loopback PostgreSQL. A reset after commit and API restart preserved one receipt. The revoked token returned 401, the modified replay returned 409 and the valid replay returned the original ID. The drawer and journal reconciled. [Recovery evidence](QA-DATABASE-CONCURRENCY.md) |
| Journal-bearing PostgreSQL restore | PASS for the recovered payment, reconciled drawer and routine expense journal. Source and restore matched and `pms:financial-integrity --hotel=1` exited 0 in the restore. [Backup evidence](BACKUP-AND-RECOVERY.md) |
| Payment, drawer and expense regression after recovery probe | PASS, 37 tests and 901 assertions on SQLite. A separate one-property run verified all 32 routine mixed-workload requests with recovery mode disabled. |
| Readiness lock contention | PASS for consistency, 780 writes per engine at 5, 25 and 100 workers. At 100 workers, one-hotel p95 was 3,254 ms on PostgreSQL and 3,691 ms on MySQL. Across ten hotels it was 433 ms and 676 ms. [Contention evidence](QA-DATABASE-CONCURRENCY.md) |
| Browser workspace readiness | PASS for live rendering on the production build. 30 idle navigations and ten timed navigations overlapped with a paced 20-hotel workload. The loaded spot sample ran 493–1,595 ms; one idle Daily Closing sample took 3.085 s. [Performance evidence](QA-LOCAL-PERFORMANCE.md) |
| Background push worker during mixed traffic | PASS for internal processing with a synthetic provider. 406 unique deliveries took 407 encrypted attempts, including one 429 retry. All 640 foreground requests completed at 204 ms p95 with no 5xx or drawer discrepancies. [Performance evidence](QA-LOCAL-PERFORMANCE.md) |
| In-scenario seven-day HTTP restart | PASS, 534 assertions on PostgreSQL and MySQL. A genuine loopback disconnect and PHP restart preserved the original receipt through token expiry, sign-in, retry and both remaining closes. Independent SQL and the finance diagnostic agreed after the test exited on each engine. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md) [Financial reconciliation](QA-FINANCIAL-INTEGRITY.md) |
| Complete supported seven-day scenario | PASS, 560 assertions on SQLite and 563 per native engine. Added individual arrival and departure, a day-three transfer and exactly one additional receipt. Independent post-run SQL matched 1,797,000 centavos across eight unique receipts, seven drawer reconciliations and 13 balanced journals on both engines. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md) |
| Migrated folio-night tax and revenue checks | PASS, 20 tests and 123 assertions in the finance group on each native connection, with its tax-register report case using a separate SQLite fixture. The migrated folio tests verify balanced tax and revenue correction, a successful subsequent close and exact ledger totals. [Financial reconciliation](QA-FINANCIAL-INTEGRITY.md) |
| Full SQLite rerun after QA-17 and the accounting fixture fix | PASS, 761 tests and 7,906 assertions. One real-engine-only skip was covered separately, and one Windows symlink warning remains. |
| Live desktop cashier and housekeeping role smoke | PASS, six browser checks in 24.3 seconds on frontend `d986f1a`, using distinct manager, reception and housekeeping accounts. PostgreSQL verified that the seeded task was untouched and the fixture drawer reconciled with zero variance after the test. [Browser evidence](QA-LOCAL-BROWSER.md) |
| Live mobile Daily Closing | PASS on frontend `efb4ece`. A synthetic manager initialized the date, resolved the open drawer blocker, recorded the review and closed the exact date. PostgreSQL confirmed the single close, zero journal discrepancy, and business-clock version 1. [Browser evidence](QA-LOCAL-BROWSER.md) |
| Daily Closing local gate | PASS. Nine tests and 130 assertions per engine cover hotel-local midnight, current and historical periods, cashier and payment blockers, and forced rollback. Two independent processes raced the real closing controller on each native engine. Exactly one close and version advance persisted, with a balanced 5,000-centavo journal. [Concurrency evidence](QA-DATABASE-CONCURRENCY.md) |

## Isolation and safety

- Database resets have been scoped to verified disposable databases in the two local QA containers.
- The developer `.env` database target has not been used for migrations. QA commands explicitly set the engine, loopback host, dedicated port, database and QA user.
- PHPUnit uses isolated in-memory SQLite.
- No Railway service was mutated, pushed, or deployed.
- Browser traces, screenshots, and videos remain local; frontend `.gitignore` now excludes generated Playwright evidence.

## Next action

Verify the remaining browser workflows and extend tax reporting coverage on the native engines. The synthetic browser database `foh_qa_browser` carries two properties with distinct admin memberships. [Local browser setup](QA-LOCAL-BROWSER.md)
