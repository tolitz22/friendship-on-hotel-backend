# Complimentary booking: controlled release (COMP-8)

Status: **NO-GO until regression evidence and isolated pilot acceptance are recorded.**

## Default state
- Backend: `BOOKING_COMPLIMENTARY_ENABLED=false`.
- Frontend: `VITE_BOOKING_COMPLIMENTARY_ENABLED=false` (build-time; rebuild to change).
- Do not enable the backend in a shared production environment for a hotel-only pilot: the switch is currently global, not a hotel allowlist.
- Existing complimentary bookings must remain visible and their financial obligations must continue to be managed even when new creation is disabled.
- Do not disable tax/accounting controls to make a complimentary booking pass; complimentary creation is incompatible with applicable enabled tax-charge writes until separately validated.

## Required release evidence
Record exact frontend/backend commit SHAs, GitHub Actions run URLs, outcomes, and reviewer/date. Require green build, frontend unit tests, mock desktop/mobile Chromium tests, backend PostgreSQL and MySQL tests, and tax/financial regression. Include complimentary creation, role denial, additional rooms, extensions, reporting, ordinary paid bookings, security deposits, incidental charges and checkout. A queued/skipped/failed run is not acceptance.

## Isolated pilot
Use a disposable staging environment/database containing synthetic Client Demo data only. Verify backup/recovery and migration status before deployment. Enable the backend switch there and clear/rebuild Laravel config cache; rebuild/redeploy the frontend with its matching flag. Verify the flags are loaded in the deployed application. Never use a live database for destructive fixtures or real guest records for acceptance.

Confirm the administrator can create a complimentary stay with a reason and explicit waiver, that front desk cannot authorize it, that waived room value is reported separately from revenue, and that optional security deposits are not receipts or accommodation income. Check that incidental charges and undisposed deposits prevent checkout; an empty reviewed complimentary folio can depart without a payment or fake cash receipt. Verify authorization history and ordinary paid bookings.

## Rollback and release decision
For failed acceptance, disable both flags, rebuild the frontend and rebuild the Laravel config cache. Do not delete bookings, authorization history, deposits, accounting entries or migrations as a rollback mechanism. Reconcile any existing complimentary stays individually. Never enable production flags until all evidence is recorded and the owner approves the rollout scope. A hotel-scoped pilot on a shared deployment requires an explicit backend allowlist before production activation.
