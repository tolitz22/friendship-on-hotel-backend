# Database concurrency evidence

Run `QA-20261130-01`, 2026-12-01. The race databases were separate from the browser, restore and compatibility-suite databases. Each was named `friendship_on_hotel_test` inside a dedicated Docker container on loopback. The PostgreSQL port was 55433 and the MySQL port was 53307. Laravel ran with `APP_ENV=testing`, array cache and sessions, a synchronous queue and external transports disabled.

After applying migrations, the run executed all 28 distinct `php scripts/real-engine-…` commands listed for the PostgreSQL and MySQL jobs in `.github/workflows/backend.yml`. Each script uses isolated synthetic fixtures and runs independent PHP workers.

| Engine | Observed result | Local command output |
|---|---|---|
| PostgreSQL 16.11 | 28 passed, zero failures | `foh-qa-pgsql-operation-races.log` in Windows TEMP |
| MySQL 8.4.13 | 28 passed, zero failures | `foh-qa-mysql-operation-races.log` in Windows TEMP |

Coverage includes last-room booking, group booking, supplier payments, employee reimbursement, no-show decisions, competing and replayed deposit allocation and refunds, and closing against certain posting and correction races. Payment and close coverage is limited to the operations named in those probes. Parallel ordinary cash receipt and checkout, readiness-sensitive room changes and housekeeping completion still require explicit operation-level evidence. The separate engine feature suites and the backup drill are tracked in their own records.
