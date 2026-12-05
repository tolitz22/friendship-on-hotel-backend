# Friendship On Hotel PMS — backend agent instructions

## Scope and sources of truth

- Repository: tolitz22/friendship-on-hotel-backend; frontend: tolitz22/friendship-on-hotel-frontend.
- Laravel 12, PHP ^8.3, Composer 2, Sanctum 4, Pest, Pint; PostgreSQL 16+ and MySQL 8.4/InnoDB. SQLite is for fast tests only.
- Use main only, per project owner direction. Inspect the current head and working tree before editing; preserve unrelated changes.
- Read this file first. For the affected domain read [business rules](docs/BUSINESS_RULES.md), [architecture](docs/ARCHITECTURE.md), and the relevant linked reference.
- Current explicit owner requirements govern intended behavior; current code, migrations, route middleware and tests establish implemented behavior. If they conflict, surface the discrepancy and fix it deliberately; never assume a requested feature is implemented or silently invent policy.
- Historical PHASE_* documents and docs/archive are reference only, not active instructions. Do not restore superseded restrictions simply because old documentation or a legacy test mentions them.
- Do not claim tests, deployment, security or production readiness without evidence.

## Non-negotiable environment safety

- NEVER run tests, schema resets, destructive seeders, race scripts or fixture scripts against any Railway, deployed, shared or real hotel database (including development).
- Before database commands inspect the effective environment, driver, host, port, database name, DB_URL, inherited shell variables and config cache without printing secrets.
- For automated tests use SQLite :memory: or the exact disposable loopback database allowed by tests/TestCase.php. Do not weaken that guard, use remote tunnels as loopback fixtures, or bypass it with manual Artisan scripts.
- Never execute migrate:fresh, migrate:reset, db:wipe, destructive rollback, truncate or delete-all on a deployed/shared database. In isolated test CI only, existing guarded scripts may reset their disposable fixture.
- Normal production migrations require explicit deployment authorization, verified target, backup/restore plan and review of destructive or locking schema changes. Do not run deployment commands as a side effect of code review.
- Synthetic browser acceptance only in the designated Client Demo property, after verifying the property identity and authorization; never mutate real guests or live bookings. Do not assume a numeric hotel ID is always safe. Database-level destructive tests remain prohibited even there.
- Never commit secrets, guest records, payment credentials, signed URLs, real logs or environment files.

## Architecture and implementation

- Follow the incremental domain organization in docs/ARCHITECTURE.md. Keep existing class namespaces, route names, dependency injection bindings, database contracts and permissions compatible during relocation. Do not advance executable restructuring on a failing baseline without identifying and resolving the relevant failures.

- Follow existing domain boundaries; inspect adjacent services, controllers, models, requests, resources, migrations and tests before introducing abstractions.
- Keep controllers focused on HTTP orchestration; put transactional business invariants in domain services and reuse existing services rather than duplicating workflows.
- Validate inputs with Form Requests or existing validators, authorize at the server, use explicit DTO/resource fields, and preserve existing response contracts.
- Keep routes/api.php a composition root. Put endpoints in the matching routes/api/{auth,hotel,platform}/ domain file or public-booking route file; preserve inherited middleware and throttling.
- Prefer clear typed PHP, small cohesive methods, existing Laravel conventions, explicit money/date types, and intentional mass-assignment allowlists.
- Use Composer lockfile for reproducible installs; do not run broad dependency updates or add packages without justification.
- Avoid N+1 queries, unbounded queries/exports, per-row aggregation, and accidental cross-hotel caches. Paginate with deterministic ordering; aggregate totals across the whole filtered dataset.

## Authorization and privacy

- Scope all tenant-owned queries, route binding, writes, jobs, reports, cache keys, exports and files to the selected hotel. Never trust a hotel ID from a client without membership/permission checks.
- Preserve auth:sanctum, active.user, hotel.member, hotel.permission and hotel.admin boundaries as appropriate. Check actual effective grants and token/session constraints, not UI labels.
- Maintain Sanctum stateful cookie/CSRF authentication for the first-party SPA and existing bearer-token clients. Do not store bearer tokens in browser localStorage or weaken CORS/CSRF for convenience.
- Hotel owner is the protected initial hotel membership (is_owner); do not conflate ownership with platform administration. Prevent ordinary staff/role operations from deactivating, demoting, reassigning or stripping owner access.
- Platform administrators may administer the platform without a hotel membership. Do not automatically confer platform privileges on a hotel owner or unrestricted tenant data access on a platform operator.
- Granular hotel roles and permission dependencies must be server enforced. Preserve protected capabilities; test grants, revocation, stale updates, cross-hotel requests and privilege escalation.
- Impersonation must preserve real actor and effective user, explicit authorization, scope, audit and termination. Never silently bypass permissions.
- Minimize guest PII in DTOs, logs, alerts and exports; protect uploads and validate file content/type/size. Do not expose internal SQL, bindings, stack traces or credential data.

## Bookings and inventory

- Use hotel-local stay dates with half-open intervals [check-in, check-out). Distinguish room type sellable capacity, assigned physical room, occupancy, housekeeping readiness and maintenance blocks.
- Never overbook or assign overlapping physical-room stays; recheck capacity and blockers inside the authoritative transaction, not only at quote time.
- Preserve the existing hotel-first ReadinessWriteGuard lock protocol for affected writers, then existing room-type/booking/folio locks in their established order. Sort multiple lock IDs consistently. Do not invent a competing lock order.
- Multi-room booking is one guest-facing booking lifecycle and consolidated account, even where storage uses linked room records. Keep linked room changes and financial settlement consistent; do not expose mixed booking statuses as the intended routine workflow.
- Honor approved early arrival/departure, extension, no-show, cancellation and room transfer rules; use existing policies and audit. Routine cancellation must not require manager approval.
- Checkout must not bypass unresolved balances/deposits, readiness or other applicable domain constraints. Create turnover exactly once with the appropriate transaction.
- Do not edit past rate-calendar dates. Use hotel-local date and reject an entire invalid mixed range.
- Housekeeping is mobile-first operationally; use existing permission and workflow rules, including starting cleaning before task checklist updates. Do not reintroduce mandatory routine manager inspection approval or conflate clean with vacant/bookable.
- Keycard/CCTV and separate group booking UI are deferred/hidden by owner direction; preserve existing backend safeguards and compatibility rather than deleting or activating integrations without approval.

## Financial integrity

- Use integer minor units and explicit currencies; use existing tax/rate snapshot and rounding rules. No floats for money or arbitrary rounding changes.
- Booking and linked-room balances must reconcile to the authoritative ledger; never calculate settlement solely from a client total.
- Routine authorized manual payment recording does not require separate manager review. Staff attestation is NOT independent bank/gateway verification. Do not remove verified settlement or refund/void safeguards.
- Cashier shifts are disabled by default; shift-free collection must remain auditable. When enabled, maintain custody, counts and reconciliation without conflating drawers with ledger balances.
- Consolidated collection, shift-free consolidated cash and authorized complimentary stays are available without new enablement flags. Do not invent new environment gates for these approved features.
- Use idempotency keys, uniqueness constraints, transactions and locked balance checks for payments, credits, refunds, settlement and checkout. Replays must not double-post; conflicting replays must fail safely.
- Never silently edit or delete posted financial/audit records. Use explicit audited corrections/reversals with applicable approval, authorization and policy.
- Keep deposits/liabilities distinct from earned revenue, discounts, taxes, refunds, expense payouts and cash movement. Cancellation/no-show loss follows recorded policy outcomes, not assumed full booking price.
- Protect financial close, historical snapshots and report semantics. Do not reintroduce mandatory night-audit workflow in UI; preserve business-date and close integrity.
- Public booking requests, holds, quotes and provider events require separate tenant/merchant binding, server-side validation, rate limits, expiry and idempotency. Do not treat mock/sandbox events or payment screenshots as verified funds.

## API and integration

- Live backend API is authoritative; do not silently fall back to mock data on errors. Coordinate breaking changes with the frontend repository; maintain camelCase DTO keys, ID types, nullability, enums, pagination and error shape.
- Keep staff, platform and public API boundaries distinct. Use appropriate 401/403/404/422/409 responses consistent with existing contract; do not disclose another property's resources.
- Read endpoints must not perform domain mutations. Limit public data and rate-limit expensive or sensitive actions.
- Verify external webhook signatures over the required raw payload and bind provider/merchant to the hotel; validate replay and event semantics before posting. Use bounded timeouts/retries and avoid network calls while holding domain locks unless the existing protocol explicitly requires it.
- Use after-commit delivery or the existing durable event mechanism for external side effects. Avoid leaking guest PII through push notifications, email, logs or telemetry.

## Database and migrations

- See docs/DATABASE_COMPATIBILITY.md. Support both PostgreSQL and MySQL; SQLite success is not production-engine proof.
- Use additive, compatible migrations and appropriate foreign keys, unique/check constraints, indexes and tenant/composite integrity. Review existing populated data and implicit MySQL timestamp defaults.
- Never rewrite a migration already applied to deployed environments; add a corrective migration. Avoid vendor SQL unless both engines have explicit equivalent implementations and tests.
- Use transaction boundaries and lock ordering consistently; measure hotel-wide lock contention and test real concurrent writers before changing inventory, readiness, settlement or checkout.
- Treat business dates as hotel-local, timestamps consistently with existing timezone conventions, and date-only fields as date-only.

## Verification

- Read docs/TESTING.md and docs/GO_LIVE_CHECKLIST.md.
- Use composer install (not update), composer validate, composer lint (Pint), PHP lint and php artisan route:list --path=api in an isolated local environment.
- After verified test isolation, run focused Pest/Laravel regression tests, then the relevant full suite. Run composer audit when dependency changes warrant it.
- Test positive/negative paths, cross-hotel access, denied permission and revocation, invalid/stale inputs, idempotency, rollback and financial totals.
- Inventory, locking, money and schema changes require both real-engine suites and relevant multi-process race tests. SQLite is insufficient.
- Inspect actual GitHub Actions results at the resulting commit; failed, skipped or unrun checks are not passes. Do not disable tests, lower security or change assertions just to make CI green.
- If behavior legitimately changes, update outdated tests with explicit policy evidence and retain negative coverage. Report pre-existing failures separately from new failures.

## Logging and operations

- Prefer structured logs with request/correlation ID and appropriate hotel/actor context; redact secrets, SQL bindings, PII, payment data and raw webhook payloads.
- Audit important mutations with real actor, effective user, scope, before/after or revision, reason when required and timestamp. Preserve append-only history.
- Make failures actionable without exposing internals. Report incomplete audit/report coverage rather than silently claiming complete or zero data.
- Preserve operational notification permissions, delivery deduplication and existing monitoring integrations.

## Completion and Git

- Commit only scoped changes to main, with clear messages; never force push, reset others' work, or overwrite concurrent changes. Verify the committed paths and resulting head.
- Update current domain docs and tests when changing approved behavior. Archive historical guidance rather than appending phase-by-phase instructions here.
- Report changed files, behavior, tests actually executed and results, remaining blockers, and migrations/config/deployment implications.
- A commit is not deployment, a migration pass is not full suite success, and green unit tests are not go-live approval. Require evidence for each claim.

## Current references

- [Security](SECURITY.md) · [Permissions](docs/PERMISSIONS.md)
- [Business rules](docs/BUSINESS_RULES.md) · [Financial integrity](docs/FINANCIAL_INTEGRITY.md)
- [Architecture](docs/ARCHITECTURE.md) · [API contracts](docs/API_CONTRACTS.md) · [Frontend handoff](docs/FRONTEND_HANDOFF.md)
- [Database compatibility](docs/DATABASE_COMPATIBILITY.md) · [Testing](docs/TESTING.md)
- [Deployment](docs/DEPLOYMENT.md) · [Go-live checklist](docs/GO_LIVE_CHECKLIST.md)
