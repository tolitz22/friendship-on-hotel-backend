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

The probe checks the database engine's specific lock error and the hotel-lock statement. The one-second timeout forces an observable wait in a small fixture. Sustained lock contention and production-capacity measurements remain open.

All 29 distinct CI race commands passed again on each engine after the scripts were changed to exit nonzero on uncaught exceptions. The pre-change logs showed no uncaught errors. A run against a deliberately invalid database name exited 1 without creating fixtures. The repeat logs are `foh-qa-pgsql-hardened-races.log` and `foh-qa-mysql-hardened-races.log` in Windows TEMP. The separate engine feature suites and the backup drill are tracked in their own records.

## Real HTTP payment interruption and restart

Using the isolated PostgreSQL performance fixture, run `node scripts/qa-local-mixed-load.mjs 1` with `FOH_QA_RECOVER_PAYMENT=1` and the same loopback database variables described in the [performance evidence](QA-LOCAL-PERFORMANCE.md). The probe uses a single synthetic property and starts its own PHP workers. It records benchmark operations and a routine expense in that disposable database.

A loopback proxy forwarded the original payment to Laravel, confirmed the upstream HTTP 201, discarded the response, and reset the cashier client's connection. The harness restarted the dedicated cashier API process and revoked the original bearer token. That token returned HTTP 401. Signing in again as the cashier and replaying the same key returned the same committed payment ID, with `replayed:true`. Changing tender and change while keeping the same net amount returned HTTP 409. PostgreSQL contained one payment and one receipt for the booking, with 120,000 centavos tendered, 8,000 change and 112,000 retained. After a 5,000-centavo expense, an independent manager reconciled the drawer at 157,000 centavos with zero variance.

The repeat run `19ebfe0b-15c1-43e2-9a3b-87d8b1ccf279` used booking 2101, shift and payment 101, and expense and journal 2. The cashier worker changed from PID 10628 to 34580. The loopback socket reset, client retry, revocation and restart happened in this separate fixture. The seven-day test exercises payment recovery after token expiry within its carry-forward simulation. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)
