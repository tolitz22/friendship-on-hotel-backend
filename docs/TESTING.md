# Safe testing runbook

## Mandatory preflight
Use a local checkout or CI with no deployed credentials. Inspect environment, effective connection, database name, host, DB_URL and cached config. Never print secrets. Never run tests or race/fixture scripts on Railway, staging, development deployments, shared databases or real hotel data.

tests/TestCase.php rejects cached config, non-testing environment and unsafe database targets before RefreshDatabase/manual fixtures. Allowed targets at the reviewed commit: SQLite :memory:, disposable loopback MySQL/PostgreSQL friendship_on_hotel_test, and the explicitly opted-in foh_qa_week_restart fixture with its documented driver/port and FOH_QA_LOCAL_WRITES value. Check current guard before use. Never bypass it. Loopback tunnels to remote data are forbidden.

For default fast suite, in a verified local shell unset inherited DB_URL, DB_CONNECTION, DB_DATABASE and other conflicting DB variables; use APP_ENV=testing, SQLite :memory:, array cache/session/mail and sync queue. Clear local configuration cache only after confirming environment.

## Commands (local isolated checkout only)
- composer install
- composer validate --no-check-publish
- composer lint
- php artisan route:list --path=api
- php artisan test --env=testing
- php artisan test tests/Feature/SpecificTest.php --env=testing
- composer audit (especially after dependency changes)

Do not run php artisan migrate against an unverified target. Test suite owns disposable test schema. Review phpunit.xml and .github/workflows/backend.yml for explicit configuration and existing scripts/run-isolated-db-tests.sh and real-engine race scripts. Only run reset commands inside verified isolated fixtures, not elsewhere.

## Regression gates
Test changed paths and full suite. Use SQLite for quick feedback; MySQL 8.4 and PostgreSQL 16+ for schema and real concurrency. For bookings, readiness, payments and checkout include contention, duplicate replay, stale inputs, cross-tenant and rollback tests. Test both default and explicitly configured legacy modes where retained. Run frontend integration/browser tests for API contract changes.

Record exact commit, command, engine, result and skipped/unrun tests. Inspect CI jobs; do not treat a migration-only pass or an early job failure as race test coverage. Synthetic browser acceptance only against confirmed Client Demo with explicit authorization; never run database-reset tests there.
