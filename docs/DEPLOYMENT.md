# Deployment and rollback

Railway hosts the backend/frontend and PostgreSQL. Actual service IDs, environments, configuration and deployment status must be verified at execution time.

1. Confirm authorized target and commit, passing relevant CI, dependency/security checks and backward compatibility.
2. Check configuration without exposing secrets: database target, Sanctum/session/CORS, app URL, storage, mail, queues, push/logging and provider mode as applicable.
3. Review migration SQL/constraints, existing-data backfill, lock impact, backups and tested restore. Require explicit authorization before production migrations or deployments. Never use destructive test commands on deployed databases.
4. Coordinate API/SPA compatibility and deployment order. Use the existing Railway release procedure; do not invent service commands or rotate keys without authorization.
5. Verify health, login, scoped reads, permission checks and appropriate synthetic workflows in confirmed Client Demo only; do not mutate real bookings for smoke tests.
6. Monitor errors, queue/push delivery, payment mismatches and DB contention; keep sensitive data out of logs.
7. Roll back application code only where schema compatibility permits. For data/schema issues use a reviewed forward fix or verified restore plan; never automatically roll back migrations or wipe data.

A main commit may trigger deployment automatically depending on Railway configuration; verify deployment status separately. Public booking and production launch require explicit go-live approval.
