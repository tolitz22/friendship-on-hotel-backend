# Database concurrency evidence

Run `QA-20261130-01`, 2026-12-01. The race databases were separate from the browser, restore and compatibility-suite databases. Each was named `friendship_on_hotel_test` inside a dedicated Docker container on loopback. The PostgreSQL port was 55433 and the MySQL port was 53307. Laravel ran with `APP_ENV=testing`, array cache and sessions, a synchronous queue and external transports disabled.

After applying migrations, the run executed all 28 distinct `php scripts/real-engine-…` commands listed for the PostgreSQL and MySQL jobs in `.github/workflows/backend.yml`. Each script uses isolated synthetic fixtures and runs independent PHP workers.

| Engine | Observed result | Local command output |
|---|---|---|
| PostgreSQL 16.11 | 28 passed, zero failures | `foh-qa-pgsql-operation-races.log` in Windows TEMP |
| MySQL 8.4.13 | 28 passed, zero failures | `foh-qa-mysql-operation-races.log` in Windows TEMP |

Coverage includes last-room booking, group booking, supplier payments, employee reimbursement, no-show decisions, competing and replayed deposit allocation and refunds, and closing against certain posting and correction races.

The subsequent `php scripts/real-engine-cash-checkout-race.php` probe passed independently on PostgreSQL 16.11 and MySQL 8.4.13 using the same isolated race databases. Two synchronized processes submitted the identical ₱1,120 payment. One posted and one replayed. PostgreSQL and MySQL each persisted one payment and one linked cash receipt, both for 112,000 centavos. Two synchronized checkout processes then attempted the paid stay. One checked it out and one returned a conflict. Each engine persisted one checkout audit, one turnover link and the checked-out state. The probe now runs in both CI engine jobs. No remote CI run was initiated by this local QA session.

The same probe races two submissions of the linked cleaning checklist and then two final inspection submissions by the same synthetic housekeeper. Each pair produced one HTTP 200 and one stale-revision conflict on both engines. Cleaning advanced the task once and left advisory readiness false. The two inspection workers advanced the task once, wrote one inspection and made advisory readiness true.

The probe also releases payment and checkout workers together for an unpaid, checked-in stay. In the observed PostgreSQL run, payment posted before checkout evaluated the bill and both operations succeeded. In the observed MySQL run, checkout returned a conflict, leaving the booking checked in with no checkout audit or turnover link. Once payment posted, a checkout retry succeeded. Each engine ended with one 112,000-centavo payment, its matching receipt, a single checkout audit referencing that receipt, and one linked turnover task. The probe accepts either lock acquisition order on either engine.

For an opt-in synthetic property, the cash checkout probe also races a front-desk check-in against an administrator opening a room-impact maintenance order. The room starts with a current approved inspection. On both engines, check-in won the observed race and wrote one lifecycle event. The maintenance order then committed, leaving the room unready for a subsequent arrival. The probe also accepts the inverse order only if check-in returns a conflict and leaves the booking confirmed with no check-in event. That inverse order was covered by the sequential feature test. Further readiness races and lock-contention measurements remain open.

The expanded probe forced five write-first interleavings on both engines. The parent held a real transaction after each readiness-sensitive write. A separate process hit the engine's one-second lock timeout on the hotel `FOR UPDATE` query. After the parent committed, a fresh process returned conflict for the same request.

| Held change | Competing operation | Persisted state after retry |
|---|---|---|
| Room-impact maintenance on a ready room | Check-in | Booking confirmed, no check-in event |
| Readiness policy opt-in | Check-in without an inspection | Booking confirmed, no check-in event |
| New housekeeping task after a ready inspection | Check-in | Booking confirmed, no check-in event |
| Current dated inventory block | Room inspection | No inspection approval |
| Checkout and an unfinished turnover task | Room inspection | Exactly one turnover link, no inspection approval |

The probe checks the database engine's specific lock error and the hotel-lock statement. The one-second timeout forces an observable wait in a small fixture. The separate contention benchmark below measures larger synchronized cohorts.

All 29 distinct CI race commands passed again on each engine after the scripts were changed to exit nonzero on uncaught exceptions. The pre-change logs showed no uncaught errors. A run against a deliberately invalid database name exited 1 without creating fixtures. The repeat logs are `foh-qa-pgsql-hardened-races.log` and `foh-qa-mysql-hardened-races.log` in Windows TEMP. The separate engine feature suites and the backup drill are tracked in their own records.

## Concurrent Daily Closing and transaction recovery

The cash checkout probe now also releases two managers in separate processes against one reviewed business date. The Laravel controller used the existing financial close service on a synthetic property and one 5,000-centavo journal. Both PostgreSQL 16.11 and MySQL 8.4.13 returned one success and one stale-date validation outcome. Independent queries found one completed close, one version advance and exactly one journal. The snapshot contained two lines totaling 5,000 centavos on each side. The unchanged cash, checkout, housekeeping and readiness checks in the same probe passed again. The existing `backend.yml` engine jobs already invoke this script.

`NightAuditReviewPhase58Test` passed nine tests and 130 assertions on SQLite, PostgreSQL and MySQL. The Manila midnight case kept the prior financial date open while the operational date advanced, rejected a review before midnight, and accepted it afterward. A separate case raised a synthetic exception after the clock update and before transaction commit. Neither the close nor the clock advance persisted, the original manager review survived, and the retry closed once. Cashier and pending-payment blockers, tenant and role checks, and month-end period setup also passed. `php artisan schedule:list` showed the platform heartbeat and push jobs. Financial rollover is performed by the explicit manager workflow. [Mobile Daily Closing evidence](QA-LOCAL-BROWSER.md)

## Real HTTP payment interruption and restart

Using the isolated PostgreSQL performance fixture, run `node scripts/qa-local-mixed-load.mjs 1` with `FOH_QA_RECOVER_PAYMENT=1` and the same loopback database variables described in the [performance evidence](QA-LOCAL-PERFORMANCE.md). The probe uses a single synthetic property and starts its own PHP workers. It records benchmark operations and a routine expense in that disposable database.

A loopback proxy forwarded the original payment to Laravel, confirmed the upstream HTTP 201, discarded the response, and reset the cashier client's connection. The harness restarted the dedicated cashier API process and revoked the original bearer token. That token returned HTTP 401. Signing in again as the cashier and replaying the same key returned the same committed payment ID, with `replayed:true`. Changing tender and change while keeping the same net amount returned HTTP 409. PostgreSQL contained one payment and one receipt for the booking, with 120,000 centavos tendered, 8,000 change and 112,000 retained. After a 5,000-centavo expense, an independent manager reconciled the drawer at 157,000 centavos with zero variance.

The repeat run `19ebfe0b-15c1-43e2-9a3b-87d8b1ccf279` used booking 2101, shift and payment 101, and expense and journal 2. The cashier worker changed from PID 10628 to 34580. The loopback socket reset, client retry, revocation and restart happened in this separate fixture. The seven-day test exercises payment recovery after token expiry within its carry-forward simulation. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

## Readiness lock contention benchmark

The benchmark used Linux PHP 8.3.37 with PCNTL, `pdo_pgsql` and `pdo_mysql` in a local Docker CLI image. `php scripts/real-engine-readiness-contention.php` requires `APP_ENV=testing`, a loopback `friendship_on_hotel_test` database, current migrations, and enough database connections for 100 workers plus the observer. In this run, a separate PostgreSQL 16.11 container used `max_connections=150` and `shared_buffers=64MB`. The MySQL 8.4.13 race container had `max_connections=151`. MySQL's `INNODB_METRICS.lock_deadlocks` counter required a temporary `PROCESS` grant for its synthetic account. The grant was revoked and the original grants verified after execution.

Each actor ran in a separate process with a verified distinct database connection. The parent forked after closing its setup connection, waited for the workers to connect, and started them at a barrier. Each worker submitted three room inspections through the Laravel readiness service. The rooms were unique to each operation, and readiness enforcement was enabled only on the synthetic properties. Duration excludes provisioning and includes the three rounds and the observer's collection. The SQL lock timing is the duration of the hotel `FOR UPDATE` query and includes round-trip time.

| Engine | Staff | Hotels | Writes | p50 ms | p95 ms | p99 ms | Hotel lock p95 ms | Writes/s | Observed waits |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| PostgreSQL | 5 | 1 | 15 | 79.81 | 173.82 | 173.82 | 136.99 | 46.7 | 5 connections, 4 peak |
| PostgreSQL | 5 | 5 | 15 | 18.26 | 38.72 | 38.72 | 1.04 | 193.2 | 0 sampled |
| PostgreSQL | 25 | 1 | 75 | 406.36 | 839.50 | 895.98 | 816.09 | 46.5 | 25 connections, 24 peak |
| PostgreSQL | 25 | 10 | 75 | 67.57 | 111.69 | 114.29 | 67.22 | 279.8 | 25 connections, 15 peak |
| PostgreSQL | 100 | 1 | 300 | 1,477.19 | 3,253.81 | 3,424.84 | 3,208.08 | 48.2 | 100 connections, 99 peak |
| PostgreSQL | 100 | 10 | 300 | 279.88 | 433.47 | 491.96 | 399.69 | 267.7 | 100 connections, 90 peak |
| MySQL | 5 | 1 | 15 | 122.55 | 298.86 | 298.86 | 251.66 | 30.1 | 14 waits |
| MySQL | 5 | 5 | 15 | 45.88 | 56.66 | 56.66 | 0.49 | 111.6 | 0 waits |
| MySQL | 25 | 1 | 75 | 545.45 | 988.67 | 1,068.81 | 969.25 | 35.4 | 74 waits |
| MySQL | 25 | 10 | 75 | 124.21 | 217.95 | 218.24 | 141.26 | 145.5 | 65 waits |
| MySQL | 100 | 1 | 300 | 2,093.34 | 3,691.27 | 3,838.29 | 3,646.00 | 37.6 | 299 waits |
| MySQL | 100 | 10 | 300 | 475.04 | 675.56 | 700.21 | 621.15 | 171.8 | 290 waits |

PostgreSQL reports distinct worker connections observed waiting and the maximum sampled simultaneous waiters. MySQL reports the change in the isolated server's InnoDB row-lock wait counter. Both engines committed all 780 writes with zero timeouts and zero deadlocks. Every persisted inspection matched its hotel, room, and actor and had exactly one associated approval event.

The first PostgreSQL run also passed integrity checks, with 100-worker p95 of 5,041 ms in one hotel and 502 ms across ten. The table reports the retest with stronger event attribution checks. The synchronized one-hotel queue dominated transaction time at 100 workers. The measurement represents short bursts of known readiness writes without HTTP or database pool queuing. Longer mixed traffic, production hardware, and a per-property workload agreed with the hotel remain outside this measurement. The local JSONL evidence is `foh-qa-readiness-pgsql-retest.jsonl` and `foh-qa-readiness-mysql.jsonl` in Windows TEMP.
