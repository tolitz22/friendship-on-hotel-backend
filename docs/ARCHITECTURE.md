# Backend architecture

Laravel 12 modular monolith with separate React/Vite frontend. PostgreSQL 16+ is the deployment target; MySQL 8.4/InnoDB is supported; SQLite is fast test support. Sanctum supports stateful SPA sessions and existing bearer clients.

## Boundaries
- routes/api.php composes API v1 domain files; public booking routes are separate from staff routes, and platform endpoints have dedicated authorization.
- Hotel middleware establishes active membership and permission checks. Controllers must still scope nested resources through hotel relationships or equivalent constrained queries.
- HTTP controllers, validation and response DTOs adapt requests to domain services; reuse the existing transactional service for each mutation.
- Inventory, room readiness, booking lifecycle, finance, housekeeping, reports and permissions are distinct domains. Use explicit integration points rather than duplicated state.
- Existing hotel-first ReadinessWriteGuard and subordinate locks coordinate affected writes. Preserve order and verify races on both real engines.
- Ledger/snapshot services own financial truth; reporting reads authoritative data and states coverage and date basis.
- External storage, push, logging and payment providers are boundary adapters: validate data and isolate side effects, retries and credentials.
- Keep API changes compatible with frontend TypeScript contracts. See [API contracts](API_CONTRACTS.md), [frontend handoff](FRONTEND_HANDOFF.md) and [database compatibility](DATABASE_COMPATIBILITY.md).

Historical architecture snapshots are available in archive and phase documents. Current code is the implementation reference; do not infer release readiness from architecture alone.

## Incremental domain organization
- Keep the modular monolith, existing database and separate frontend. Organize new business operations in cohesive domain folders (Bookings/Reservations, Rooms/Availability, Housekeeping, Finance, Reports, Staff, Platform) according to actual ownership; do not split transactional invariants simply to achieve a folder layout. Existing `Domain/Reservations`, `Domain/Keycards` and `Services/Finance` remain supported during migration.
- Keep Laravel HTTP controllers, requests, resources, middleware, policies and models in their conventional layers where useful. Extract small cohesive actions from controllers only with matching tests; avoid speculative repositories and duplicate services. Prefer explicit domain integration points.
- Before moving a PHP class, inventory namespace references, container bindings, route definitions, reflection/class-string references and serialized job/event payloads. Preserve compatibility where required; check Composer PSR-4 discovery, route caching and worker compatibility. Do not move historical migrations, alter schemas, rename endpoints or change permissions as part of a structural slice.
- Preserve transaction boundaries, hotel-first lock order, tenant scope, idempotency and financial semantics. Keep existing test entry points and CI coverage; move test organization only after verifying test discovery and isolated engine scripts.
- Use one atomic commit per small slice. Record baseline failures first, verify focused tests and appropriate PostgreSQL/MySQL suites plus route/config checks, and stop on newly failing checks. Roll back via a normal revert commit if necessary; never force-push or run destructive database commands on deployed environments.
- Initial migration stage is documentation-only for the backend until the existing validation failures are understood; no schema, config, dependency or runtime changes are required for this stage.

### Booking release orchestration

`App\Domain\Reservations\ReservationReleaseService` owns the existing atomic linked-room cancellation and no-show orchestration. `ReservationBookingController` retains HTTP response adaptation. Existing `ReservationBookingService`, `FolioAccountingService`, `NoShowWorkflow`, and `ReadinessWriteGuard` remain authoritative for per-room status, accounting, policy and locks. Route methods, permissions, retry semantics, audit events, response DTOs and database schema are unchanged. Candidate verification pending; do not infer deployment or database compatibility from the structural extraction.

### Consolidated billing and collection (structural candidate)

`ConsolidatedPaymentPlanner` owns the existing locked allocation preview, shared by the preview endpoint and payment collection. `ConsolidatedPaymentCollectionService` owns the existing idempotent, atomic receipt and child-payment transaction. HTTP validation and response adaptation remain in the controllers; the preview controller retains its previous public `plan` entry point as a forwarding method. The existing folio, cashier, refund, settlement and audit services remain authoritative. No SQL, allocation order, financial policy, configuration, permission or response contract has changed. Candidate validation pending, including the existing isolated real-engine financial suites.

- Billing follow-up candidate extracts the existing authoritative settlement statement reader from `FolioSettlementService`. The public `statement` method remains compatible; queries, balance calculations, sign-off integrity checks and checkout policy evaluation are unchanged. Mutation services and transaction boundaries remain in the existing service. Validation pending.

### Booking history and audit trail (candidate)

`ReservationHistoryReader` owns scoped booking-event retrieval, linked membership and response mapping; `BusinessAuditReader` owns the existing bounded read-only source union, stable cursor and missing-schema recovery. Controllers retain validation and HTTP status adaptation. Booking history adds `meta.memberBookingIds` to the existing group metadata so consumers can validate linked-room event IDs; room labels describe current assignments, not historic snapshots. Existing permissions, source ranks, audit writes and schema remain unchanged. No claim of comprehensive financial or special-request audit coverage is made. Verification pending.
