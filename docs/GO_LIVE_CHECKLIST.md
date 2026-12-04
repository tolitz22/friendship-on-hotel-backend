# Go-live gates

Status baseline: reviewed backend commit c21d7c5906bc88e057e959bacfb0b0370752fc2f (2026-12-05 Manila). Update evidence when the code changes; this is not a perpetual test status report.

## Known blockers at baseline
- [Laravel backend validation](https://github.com/tolitz22/friendship-on-hotel-backend/actions/runs/47384245661): SQLite full suite 842 passed, 4 failed, 1 skipped. MySQL/PostgreSQL suites stop on staff permission failures before later race gates.
- [Backend quality checks](https://github.com/tolitz22/friendship-on-hotel-backend/actions/runs/47384245574): SQLite feature suite failed; MySQL migration job passed.
- [Tax financial regression](https://github.com/tolitz22/friendship-on-hotel-backend/actions/runs/47384245604): full suite failed; MySQL and PostgreSQL migration jobs passed.
- HotelStaffPermissionsTest: two failures; permission dependency validation rejects legacy grants (422). Inspect intended grants and fix tests or code without removing security.
- PlatformHotelTest: initial owner staff read returns 403 instead of expected 200. Diagnose middleware/token/owner grants and verify actual owner protection.
- ReservationOperationsPhase22Test: front-desk inventory-block read returns 200 instead of historical expected 403. Reconcile with delegated read policy and retain negative access tests.

## Release checklist (unchecked until evidence exists)
- [ ] Current main backend full suites pass on SQLite, MySQL, PostgreSQL; all relevant real-engine race scripts pass.
- [ ] Migrations on existing representative schema and fresh installations; backups and restore verified.
- [ ] Cross-hotel isolation, protected owner, platform bootstrap, granular role grants/revocation and impersonation tested.
- [ ] Booking inventory, no-show, amendments, early arrival/departure, room transfers, readiness and multi-room lifecycle tested.
- [ ] Consolidated payment/checkout, complimentary stays, deposits, cancellations, tax/ledger/expense reports and idempotency reconciled.
- [ ] Shift-free and enabled cashier modes tested; financial close and historical snapshots verified.
- [ ] Frontend production build and browser tests pass; synthetic seven-day role-based operations acceptance in confirmed Client Demo only.
- [ ] Public booking availability/hold expiry, security, request lifecycle and provider sandbox/live distinction verified before public release.
- [ ] Monitoring, push, storage, queue, access controls, rollback and support procedures verified.
- [ ] Owner approves operational policies, fiscal treatment and production/public go-live.
