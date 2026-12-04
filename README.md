# Friendship On Hotel PMS — Laravel Backend

Laravel 12 / PHP ^8.3 / Sanctum API. Frontend: https://github.com/tolitz22/friendship-on-hotel-frontend. PostgreSQL 16+ and MySQL 8.4 are supported targets; SQLite is for isolated tests.

## Local setup
Use a local checkout, Composer 2 and required PHP database extensions. Run composer install from the backend directory, copy .env.example to a local .env, generate a local app key, and configure a new local database. Never copy Railway credentials to a test environment. Verify the effective connection and clear local config cache before running php artisan migrate on that new database. Use php artisan serve --host=127.0.0.1 --port=8000 for local API. Inspect php artisan list for authorized bootstrap commands; platform hotel creation establishes the initial protected owner.

## Development and testing
Read [AGENTS.md](AGENTS.md) before changes and [safe testing](docs/TESTING.md) before executing tests. Composer lockfile is committed. Use composer lint, route:list and focused/full Laravel tests only in isolated fixtures. Never run tests against a deployed database. CI covers SQLite and real database engines; check actual results.

## Current documentation
- [Business rules](docs/BUSINESS_RULES.md), [architecture](docs/ARCHITECTURE.md), [API contracts](docs/API_CONTRACTS.md), [frontend handoff](docs/FRONTEND_HANDOFF.md)
- [Permissions](docs/PERMISSIONS.md), [financial integrity](docs/FINANCIAL_INTEGRITY.md), [security](SECURITY.md)
- [Database compatibility](docs/DATABASE_COMPATIBILITY.md), [deployment](docs/DEPLOYMENT.md), [go-live checklist](docs/GO_LIVE_CHECKLIST.md)

Historical phase notes are retained for reference and are not current rules. A commit or successful migration alone is not production readiness.
