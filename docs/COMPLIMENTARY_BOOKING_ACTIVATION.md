# Complimentary bookings: release verification (COMP-8)

Complimentary accommodation is a standard booking feature. No frontend or backend environment variable is needed. Only an authorized hotel administrator may approve a complimentary stay; the public website and ordinary front desk staff cannot authorize a waiver. An administrator must supply the reason. Existing tax, inventory, payment, deposit and audit controls remain applicable.

## Release acceptance
Record exact frontend/backend commit SHAs and GitHub Actions run outcomes. Require green build, unit tests, desktop/mobile Chromium tests, backend PostgreSQL and MySQL tests, and tax/financial regression. Verify ordinary paid bookings, complimentary creation, role denial, additional rooms, extensions, reporting, security deposits, incidental charges and checkout. A queued, skipped or failed run is not acceptance.

Use isolated synthetic Client Demo data only. Confirm waiver reporting is separate from revenue, optional security deposits are not receipts, and unresolved incidental charges or deposits block checkout. Empty reviewed complimentary folios may depart without fake cash receipts. Do not disable tax/accounting controls to force acceptance.

## Rollback
If regression fails, revert the offending deployment through the normal release process and reconcile existing complimentary stays. Do not delete booking records, deposits, accounting entries, authorization history or migrations. Verify data compatibility before deploying an older version.
