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
