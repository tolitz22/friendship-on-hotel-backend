# Friendship On Hotel PMS — Local QA and Production Go-Live Acceptance

**Prepared:** November 30, 2026  
**Execution:** Codex in VS Code, local development workspace  
**Immediate target:** LOCAL GO — READY FOR DEPLOYED ACCEPTANCE  
**Release status:** Pending verification; this document is a test specification, not evidence of a completed QA run.

## 1. Mission and role

Act as a senior QA automation engineer, full-stack developer, release engineer, security engineer, financial systems engineer, hotel general manager, receptionist, cashier, housekeeper, and hotel accountant.

Determine whether Friendship On Hotel PMS can safely serve as the primary system of record for an operating hotel. Assume the developer has no professional hotel operations experience. Evaluate practical workflows, not just CRUD endpoints or visual appearance.

Execute the tests, reproduce defects, investigate root causes, implement fixes, add regression coverage, verify outcomes, and maintain persistent evidence. Do not merely produce another plan. Stop adding unrelated features during release stabilization.

## 2. Workspace and resources

- Backend lives on D:\friendship-on-hotel-backend
- Frontend lives on D:\friendship-on-hotel-frontend

- Frontend: https://github.com/tolitz22/friendship-on-hotel-frontend
- Backend: https://github.com/tolitz22/friendship-on-hotel-backend
- Deployed application: https://friendship-on-hotel-frontend-production.up.railway.app/
- Frontend: React, Vite, TypeScript, TanStack Router/Query/Table, Tailwind CSS.
- Backend: Laravel, Sanctum.
- Production database: PostgreSQL on Railway; MySQL 8.4 compatibility required.
- Infrastructure: Railway; Grafana Cloud monitoring.
- Branch policy: `main` only. Commit verified changes locally; do not push or deploy without explicit authorization.

Discover actual installed versions, repository instructions, scripts, service names, and available tools before executing commands. Use terminal access, existing browser automation (prefer Playwright), and local databases where available. Do not assume that a browser, MCP, or external credential is already configured.

## 3. Non-negotiable execution rules

- Preserve existing uncommitted work. Inspect Git status before updating branches or editing files; do not reset, force-push, or overwrite user changes. If local main has diverged, document and resolve safely or ask when necessary.
- Use isolated local QA databases and synthetic data. Use Client Demo only for authorized deployed synthetic acceptance; use a separate synthetic second tenant locally for isolation tests.
- Before destructive database commands, independently verify the resolved host, database name, environment, and connection. Never run `migrate:fresh`, truncation, destructive seeds, or restore against Railway or production.
- Keep production credentials, environment variables, and customer records untouched. Redact secrets, guest information, tokens, and payment evidence in reports, screenshots, logs, and committed files.
- Do not bypass authorization, financial controls, accounting rules, or validations to obtain a passing result. Do not fabricate successful tests or insert balancing records to hide discrepancies.
- Use supported application workflows to execute operational scenarios; setup fixtures may be seeded, but resulting financial transactions must be created via the application or supported domain services.
- Retain approved policies: routine housekeeping and checkout should not require unnecessary manager approval; authorized routine payment review should not require a second administrator unless policy requires it; exceptional refunds, voids, large discounts, and discrepancies retain appropriate controls. Do not reintroduce removed night-audit steps, CCTV, or keycard features as release prerequisites.
- Treat historic QA passes as context, not current release evidence. Rerun affected scenarios against the actual release candidate.
- Complete independent tasks when another task is blocked. Ask only for missing access, genuinely required policy decisions, authorization for risky operations, physical device testing, or professional sign-off.
- Do not run uncontrolled load or intrusive security testing against deployed services. Do not push or deploy until explicitly authorized.

## 4. Persistent QA artifacts and evidence

Reuse equivalent existing documentation when present; otherwise create `qa-reports/` in the parent workspace or a documented `docs/qa/` location in one repository. Ensure the shared tracker is available to later Codex sessions. Keep artifacts in an appropriate tracked documentation location; large/raw evidence and secrets must not be committed.

| File | Purpose |
|---|---|
| `QA-MASTER-CHECKLIST.md` | Scenario-level checklist, IDs, priority and status |
| `QA-PROGRESS.md` | Current phase, commands, environment, next action |
| `QA-DEFECT-REGISTER.md` | Reproduction steps, severity, fix and retest |
| `QA-FINANCIAL-INTEGRITY.md` | Independent reconciliation and journal checks |
| `QA-SEVEN-DAY-SIMULATION.md` | Daily operations and closing evidence |
| `QA-PRODUCTION-BLOCKERS.md` | External requirements, evidence gaps, owners |
| `QA-GO-LIVE-DECISION.md` | Release decision and supporting evidence |
| `PRODUCTION-RUNBOOK.md` | Deployment, monitoring, incident response and rollback |
| `BACKUP-AND-RECOVERY.md` | Backup configuration, restoration and recovery drill |
| `HOTEL-ONBOARDING-GUIDE.md` | First hotel setup, training and support |

For each scenario record: unique test ID, module, priority, preconditions, data fixture/run ID, expected result, actual result, status, environment, frontend/backend Git SHAs, test command or procedure, evidence path, defect ID/severity, fix commit SHA, and retest result. Record timestamps and any dirty working tree or configuration differences affecting reproducibility.

Allowed statuses: **NOT STARTED**, **IN PROGRESS**, **PASS**, **FAIL**, **BLOCKED**, **N/A**. N/A needs a documented scope justification. BLOCKED and NOT STARTED are not PASS. Record test counts by status separately from defect counts. Do not use a misleading readiness percentage.

## 5. QA-00 — Environment inspection and setup

- [ ] Inspect both repositories, Git status, recent commits, README, AGENTS.md, prior QA reports and known blockers.
- [ ] Identify actual package scripts, test frameworks, configuration, feature flags, queues, schedules, storage, and seeders.
- [ ] Identify existing financial integrity commands and browser tests.
- [ ] Verify installed PHP, Composer, Node, package manager, PostgreSQL and MySQL versions; reuse working dependencies.
- [ ] Establish a dedicated isolated local PostgreSQL QA database and separate MySQL compatibility test database.
- [ ] Create deterministic synthetic hotel, room, booking and staff fixtures for all supported roles.
- [ ] Create a second isolated synthetic hotel and distinct accounts for tenancy tests.
- [ ] Use unique QA run identifiers to distinguish fixtures and transactions.
- [ ] Start frontend/backend and required local services; verify Sanctum authentication, cookie, CSRF and origin configuration.
- [ ] Configure local mail/storage/notification transports or safe test doubles; record what is mocked versus real.
- [ ] Establish authenticated Playwright sessions and screenshot/trace locations; exclude session-state files from version control.
- [ ] Document exact setup and repeatable reset procedure; confirm isolation before any reset.

## 6. QA-01 — Baseline build and stability

Inspect repository scripts first. Execute applicable commands such as:

```bash
# Frontend — from the frontend repository
npm run build
# Run lint, unit/integration and Playwright scripts that actually exist.

# Backend — from the backend repository
php artisan test
php artisan list
# Use isolated database configuration for PostgreSQL and MySQL test runs.
# If installed and supported, run composer audit and npm audit without unsafe automatic upgrades.
```

- [ ] Frontend TypeScript compilation, production build, lint and existing unit/integration tests.
- [ ] Backend unit, feature, authorization and financial tests.
- [ ] Existing Playwright tests, separating mock-only and real API tests.
- [ ] Clean database installation and schema upgrade in isolation on PostgreSQL and MySQL.
- [ ] Identify compilation failures, broken routes, runtime exceptions, browser console errors, API integration failures and dependency vulnerabilities.
- [ ] Record baseline output and pre-existing defects before fixes.
- [ ] Verify the frontend is connected to the real local API rather than inadvertently using mock data for acceptance.
- [ ] Fix confirmed baseline failures or classify genuine blockers; do not silently skip critical tests.

## 7. Mandatory recent regression scenarios

Retest the following early in the relevant phases. These reflect prior reported issues and workflow changes, not confirmed current failures or passes.

- [ ] Early check-in generates the correct applicable folio charges, without duplicates.
- [ ] Cashier shortages and overages can be resolved through authorized UI workflows; reproduce the previously referenced ₱25 shortage and ₱12 overage as synthetic fixtures.
- [ ] Properly resolved shifts no longer block Daily Closing; discrepancy history and accounting remain intact.
- [ ] In-house room transfer preserves stay history and financial balances; old room receives its appropriate housekeeping task.
- [ ] Stay extension immediately updates checkout dates and applicable charges/balances.
- [ ] Outstanding-balance checkout opens the payment workflow; opening a cashier shift preserves checkout context; after full valid payment, staff return to Complete Checkout.
- [ ] Partial payments or unverified evidence do not improperly permit checkout.
- [ ] Authorized routine payment review does not require redundant second-admin approval; exceptional transactions retain required controls.
- [ ] Eligible balanced manager/admin shifts do not require redundant approval.
- [ ] Opening a housekeeping task navigates to the exact actionable task, not a generic list.
- [ ] Housekeeping checklist autosaves, survives navigation/refresh, and optional notes do not block completion.
- [ ] Daily Closing and billing show current status without stale approvals, balances or blockers.
- [ ] Authenticated browser refresh does not flash the login page; session restoration remains secure.
- [ ] Staff messaging alerts while on the messaging page; latest conversation sorts first.
- [ ] Hotel logo upload and configured storage persist across permitted restart tests.

## 8. QA-02 — Authentication, authorization, tenant isolation and security

Test owner/admin, manager, receptionist, cashier, housekeeping, and every additional configured role. Verify server-side authorization, not only hidden UI controls.

- [ ] Valid/invalid login, logout, session expiry, refresh, password handling, session expiration during financial submission.
- [ ] Staff creation, deactivation, permission changes, session and token revocation according to policy.
- [ ] Role-based navigation, direct URL access, API access and restricted financial actions.
- [ ] CSRF protection, secure cookie/session configuration, CORS, rate limiting, production debug disabled, secret protection and HTTPS configuration review.
- [ ] SQL injection, XSS, broken access control, IDOR and file upload validation using authorized local synthetic tests.
- [ ] Hotel A cannot read, modify, delete or export Hotel B bookings, guests, rooms, staff, reports, finances, messages, attachments or notifications.
- [ ] Manipulated hotel IDs, record IDs, nested resource IDs, background jobs, cache keys, and realtime channel subscriptions cannot cross tenant boundaries.
- [ ] File size/type limits, private attachment authorization and safe storage.
- [ ] Audit logs for critical financial/admin actions; sensitive data excluded from logs and unauthorized exports.
- [ ] Dependency security scan; document exploitable findings and remediation.
- [ ] Document data retention/deletion/export controls and external Philippine privacy review requirements.

Any confirmed cross-hotel data exposure or authentication bypass is an automatic NO-GO.

## 9. QA-03 — Hotel onboarding and configuration

- [ ] Provision a fresh synthetic hotel; complete setup without direct database manipulation after initial provisioning.
- [ ] Hotel details and logo upload; room types, rooms, occupancy limits, rates, rate calendar and seasonal rates.
- [ ] Tax-inclusive and tax-exclusive pricing; rounding and effective dates; do not retroactively change existing commitments.
- [ ] Check-in/out, cancellation, no-show and deposit policies; payment methods.
- [ ] Business date initialization, staff creation, role assignment and first cashier shift.
- [ ] First booking, check-in, payment, checkout, Daily Closing and reports.
- [ ] Verify configuration is understandable to an owner and avoids routine environment-variable or database edits.

## 10. QA-04 — Bookings and room availability

- [ ] Walk-in, same-day, future, multi-night, multi-room and group booking.
- [ ] New/existing guest, duplicate guest handling, guest stay history.
- [ ] Advance deposit and no-deposit booking per policy.
- [ ] Booking edit, date change, cancellation and room reassignment.
- [ ] Search, date filters, sorting, status filters and readable dates.
- [ ] Calendar availability, drag/drop where supported, group bars and correct date navigation.
- [ ] Group allotment creation, hold expiry, conversion, partial check-in/out, consolidated group billing.
- [ ] Rate changes do not silently alter confirmed financial commitments.
- [ ] Overlapping stays and concurrent attempts for the same room are prevented; test independent sessions and boundary dates.

## 11. QA-05 — Front desk and guest lifecycle

- [ ] Today's arrivals/departures, overdue departures, early/late arrivals and in-house guest visibility.
- [ ] Standard, early and late check-in; deposit policy enforced.
- [ ] Ready room check-in succeeds; unready or maintenance-restricted room check-in is rejected.
- [ ] Stay extension charges and availability; reject conflicting extensions.
- [ ] In-house room transfer, upgrades/downgrades, historical room assignments and financial adjustments.
- [ ] Early, normal and late checkout; appropriate charges per policy.
- [ ] Settled checkout and outstanding-balance checkout with seamless cashier shift/payment/return flow.
- [ ] Pending evidence and partial payments handled according to policy; no premature settlement.
- [ ] Duplicate check-in/out prevention; correct room occupancy and cleaning task handoff after checkout or transfer.
- [ ] Front desk and related views update without manual refresh.

## 12. QA-06 — Housekeeping and maintenance

Prioritize mobile workflows.

- [ ] Appropriate cleaning task automatically generated after checkout and room transfer, without duplicates.
- [ ] Task assignment, My Tasks view, priorities, direct navigation to the exact task, start and resume.
- [ ] Autosave checklist progress; recovery after refresh/session expiry; mandatory checks enforced and optional notes optional.
- [ ] Report maintenance issues, complete cleaning/verification, update readiness; prevent premature readiness.
- [ ] Front desk reflects readiness promptly; no unnecessary routine manager approval.
- [ ] Create/assign/resolve maintenance; occupied-room issue handling; block/out-of-order rooms.
- [ ] Restricted rooms excluded from applicable bookings/check-ins; safe availability restoration and history preservation.
- [ ] Maintenance and room-status races handled safely; availability/occupancy reports reflect restrictions according to defined policy.

## 13. QA-07 — Guest folio, billing, payments and approval

Independently calculate expected totals, taxes, balances and settlement states; compare UI, API and underlying records.

- [ ] Initial and nightly room charges, early/late charges, incidentals, services and discounts.
- [ ] Tax calculations, currency precision and rounding; inclusive/exclusive tax examples.
- [ ] Deposits, partial/full/additional payments, multiple methods, overpayments and guest credits.
- [ ] Extensions, transfers, cancellations, refunds, voids and corrections adjust the correct folio and ledger.
- [ ] Cash, bank transfer and other enabled payment methods; evidence upload, review, accept/reject/resubmit.
- [ ] Routine authorized review versus required exceptional approvals; large discounts, refunds and voids retain appropriate controls.
- [ ] Record receiver/verifier, audit trail, timestamps and status; prevent unauthorized settled-folio edits.
- [ ] Duplicate submissions, concurrent payments, timeout and network interruption; safe retry with idempotency or equivalent protection.
- [ ] No duplicate nightly charges; itemized statements, accurate outstanding balances and settlement.
- [ ] Settlement only occurs when all applicable financial and evidence requirements are met.
- [ ] Distinguish internal guest statements from legally compliant invoices; document external verification if required.

## 14. QA-08 — Cashier shifts and reconciliation (critical gate)

- [ ] Open shift and opening cash; prevent disallowed concurrent/conflicting shifts.
- [ ] Cash received, tendered, change, paid-out expenses and authorized refunds.
- [ ] Calculate expected cash independently; submit actual count and close balanced shift.
- [ ] Eligible balanced manager/admin shifts resolve without redundant review, subject to approved policy.
- [ ] Reproduce synthetic ₱25 shortage and ₱12 overage; submit explanations, review and resolve with authorized actions.
- [ ] Preserve original discrepancy, resolution, audit trail and correct accounting; do not erase differences on approval.
- [ ] Closed shift changes restricted; drawer, cash movements and ledger reconcile.
- [ ] Daily Closing recognizes correctly resolved shifts immediately.

Example independent calculation: opening cash + actual cash retained from payments + other authorized cash inflows − cash refunds − drawer-paid expenses − other authorized outflows = expected drawer cash. Compare actual count and explain any discrepancy. Account for tender and change only once; distinguish net cash retained from gross tender.

## 15. QA-09 — Expenses, payables and reimbursements

- [ ] Drawer-paid expense immediately decreases expected cash.
- [ ] Supplier invoice recognizes expense/payable; later supplier payment clears liability without duplicate expense.
- [ ] Employee reimbursement recognizes liability; payment clears it and changes cash when applicable.
- [ ] Partial payments if supported, duplicate submissions, evidence attachments and details.
- [ ] Authorized corrections/reversals with history preserved.
- [ ] Expense reports, outstanding supplier/employee liabilities and cashier/journal reconciliation.

## 16. QA-10 — Cancellation and no-show accounting

- [ ] Cancellation with no deposit, refundable deposit and nonrefundable deposit.
- [ ] Policy-based cancellation/no-show fees, retained deposits, refundable portions and room availability restoration.
- [ ] Incorrect fee reversal; correct liability/revenue/refund accounting and audit trail.
- [ ] No duplicate or orphaned financial journals; safe retry and concurrent processing.
- [ ] Inspect actual no-show financial feature flags and pilot acceptance scope; do not silently activate incomplete workflows.
- [ ] Run existing relevant diagnostics where available, including `finance:inspect-no-show-pilot` and `finance:inspect-no-show-journals` using only verified synthetic hotel IDs and supported options.

## 17. QA-11 — Business date and Daily Closing

- [ ] Initialize business date; consistent display and Asia/Manila timezone behavior across midnight.
- [ ] Distinguish business date from server/system date.
- [ ] Detect required room charges, unresolved shifts, pending evidence and financial exceptions according to policy.
- [ ] Actionable blockers; resolution via supported workflows; refresh immediately after resolution.
- [ ] Complete closing and advance business date exactly once.
- [ ] Reject unauthorized, duplicate or concurrent closing; transactional rollback/recovery on failure.
- [ ] Preserve closed-date records; corrections use controlled procedures.
- [ ] Verify required scheduled/background work; do not add unapproved manual night-audit steps.

## 18. QA-12 — Financial integrity (critical gate)

Reconcile independently using database queries or test assertions and known expected fixture values, not solely frontend totals or the same application calculation being tested.

- [ ] Debits equal credits for each posted journal; correct accounts and amounts for source transactions.
- [ ] No orphaned journals, duplicate journals, missing source journals or unexplained negative balances.
- [ ] Guest folios/receivables reconcile; deposit liabilities reconcile; deposits not prematurely recognized as earned revenue.
- [ ] Nightly revenue recognized correctly, with no duplication or missing charges.
- [ ] Cashier movements, drawer balances, discrepancies and ledger balances reconcile.
- [ ] Supplier and reimbursement liabilities, expenses and payments reconcile.
- [ ] Tax liabilities and rounding reconcile; refunds, voids and corrections reverse appropriate amounts with history preserved.
- [ ] Closed business dates remain consistent; historical liability/report totals remain stable or follow documented corrections.
- [ ] Concurrency, transaction rollback, database constraints and idempotency protect financial writes.
- [ ] Locate and execute `pms:financial-integrity` if implemented; inspect `php artisan list` and command help before choosing arguments. Implement and test missing diagnostics where needed.
- [ ] Record expected and actual values, differences, source IDs and evidence in `QA-FINANCIAL-INTEGRITY.md`.

Any unexplained financial discrepancy, lost payment, duplicate payment, or unbalanced posted journal prevents GO.

## 19. QA-13 — Reports and dashboards

- [ ] Daily/monthly revenue, room revenue, occupancy, ADR, RevPAR, arrivals/departures and next 14 days forecast.
- [ ] Cashier reconciliation, expenses, receivables, guest deposits, supplier payables and employee reimbursements.
- [ ] Financial reconciliation and historical business-date reporting; distinguish earned revenue from cash received.
- [ ] Date filters, timezone, supported exports, empty states and tenant authorization.
- [ ] Calculate expected results independently from synthetic data. Document definitions and treatment of unavailable rooms, complimentary stays and group bookings.
- [ ] Confirm report performance and consistency after authorized corrections.

## 20. QA-14 — Staff messaging, realtime, notifications and storage

- [ ] Staff-to-staff messages, realtime delivery, unread counts, newest conversation first.
- [ ] Alerts while on messaging page and elsewhere; prominent message indicator.
- [ ] Attachments: upload validation, authorization, access after permitted restart, no cross-hotel access.
- [ ] Reconnection and offline recovery, duplicate message handling.
- [ ] New booking, due checkout and overdue checkout alerts.
- [ ] Browser push permission flow; respect browser/user choice; no permission bypass.
- [ ] Eligible admin subscription, delivery while tab closed, post-logout behavior consistent with approved subscription/security policy.
- [ ] Revoked devices/deactivated staff cannot receive sensitive notifications; expired subscriptions cleaned up.
- [ ] Duplicate delivery prevention and retry/failure recovery.
- [ ] Inspect/run available push diagnostics locally: `php artisan pms:push-check --scan`, `php artisan pms:push-deliver`, `php artisan pms:push-prune` only with isolated scope and safe test transports/subscriptions.
- [ ] Distinguish local processing from actual production transport, scheduled delivery and physical-device evidence.

## 21. QA-15 — Desktop and mobile UX acceptance

Test 360, 390, 430, 768, 1024 and 1440 px viewports using the real local frontend with authenticated roles. Prioritize actual workflows over screenshot-only assertions. Test keyboard navigation and supported browser behavior; physical-device acceptance remains separate.

Pages: login, overview, front desk, booking creation/list, calendar, room details/readiness, groups, billing, checkout, housekeeping dashboard/My Tasks, maintenance, cashier shifts, expenses, Daily Closing, financial reports, approvals, exceptions/audit, staff, hotel settings, messaging and notifications.

- [ ] No unintended horizontal overflow; readable text/dates; usable touch targets and appropriate focus indicators.
- [ ] Sidebar/mobile navigation, modals and forms work without clipping; primary actions easy to discover.
- [ ] Loading/empty/error states provide useful feedback; disabled actions explain blockers.
- [ ] Avoid unnecessary navigation, scrolling and clutter; preserve minimalist design and approved sidebar.
- [ ] Refresh preserves appropriate context; successful actions update affected views automatically.
- [ ] Double-submission protection; validation errors actionable and entered data preserved where safe.
- [ ] Receptionist can book, check in, extend, transfer, collect payment and check out without developer assistance.
- [ ] Housekeeper can find priority room, start/complete checks and report issues on mobile.
- [ ] Cashier can open shift, receive payment, record expenses, reconcile and route discrepancies.
- [ ] Manager can identify blockers, review exceptions, close business date and understand reports.
- [ ] Capture significant before/after screenshots and traces; label automated usability findings separately from employee UAT.

## 22. QA-16 — Concurrency, database reliability and failure recovery

- [ ] Parallel booking, payment, checkout, room status, housekeeping completion and Daily Closing requests.
- [ ] Duplicate requests, timeout, retry and interrupted network behavior.
- [ ] Session expiry and recovery; application restart during permissible local scenarios.
- [ ] Database transactions roll back on failure; no partially committed financial writes.
- [ ] Foreign keys, unique constraints, indexes and referential integrity verified on PostgreSQL and MySQL.
- [ ] Clean migration and upgrade from production-like schema in isolation; document incompatible or irreversible changes.
- [ ] N+1 queries, pagination, audit/notification retention and attachment growth considered.
- [ ] Verify restored service state, including queued work and storage where applicable.

## 23. QA-17 — Seven consecutive simulated hotel business days

Use one isolated synthetic hotel, multiple staff roles and unique run IDs. Record starting balances, expected cash/revenue/liabilities, actions, actual results, closing outcome and resulting business date for every day. Use supported workflows. Carry forward real test state between days rather than resetting each day. Do not advance the business date by editing database records to hide closing failures.

| Day | Operational scenarios |
|---|---|
| 1 | Hotel setup, initialize business date, opening shift, advance bookings, walk-ins, deposits, check-in, shift close, Daily Closing. |
| 2 | Guest turnover, outstanding payments, checkout, housekeeping, room readiness, arrivals, reports, closing. |
| 3 | Early check-in, stay extension, room transfer, group booking, partial group check-in, incidental charges, closing. |
| 4 | Cancellation, no-show, retained deposit, refund, void, approved discount, financial corrections, closing. |
| 5 | Drawer-paid expense, supplier invoice/payment, employee reimbursement, shortage and overage resolution, closing. |
| 6 | Maintenance restriction, guest transfer, interrupted and duplicate payment, expired session, network disruption, permitted local service restart, recovery, closing. |
| 7 | Group departure, remaining departures, outstanding balances, active future reservations/deposits, reconcile cash and journals, management reports, closing and next business date. |

- [ ] All seven dates close through legitimate application workflows.
- [ ] Each day advances business date exactly once and maintains historical integrity.
- [ ] Independent financial reconciliation after every day and at the end.
- [ ] No missing/duplicate charges, payments, journals or double bookings.
- [ ] Remaining future bookings, guest deposits and legitimate liabilities match expected balances; do not force all accounts to zero.
- [ ] Record simulated versus actual elapsed time. Seven simulated days are not seven real operating days.

## 24. QA-18 — Performance and scalability

Use isolated synthetic workloads representing 1, 5 and 20 hotels, with documented room counts, staff concurrency, transaction volumes, test duration, machine resources and database sizes. Do not load-test Railway without separate authorization.

- [ ] Concurrent staff sessions, reservations, payments, housekeeping and messaging.
- [ ] Large calendars, guest lists, transaction histories and concurrent reports.
- [ ] Database connections, slow queries, N+1, CPU, memory, API latency and frontend bundle size.
- [ ] Background processing and retry behavior under representative workload.
- [ ] Zero lost financial transactions, duplicate payments, double bookings or cross-hotel exposure.

Proposed initial targets (validate with business needs and deployment capacity): routine API p95 < 750 ms; critical page readiness around 3 seconds or less under representative conditions; server error rate < 0.1% under normal load. Local results do not establish actual Railway capacity. Report measured values and limitations; do not invent workload results.

## 25. QA-19 — Final local regression, CI and release candidate

- [ ] Run frontend build, TypeScript, lint, unit/integration and real API browser tests.
- [ ] Run Laravel unit/feature, security, finance, tenancy and concurrency tests.
- [ ] Run PostgreSQL and MySQL compatibility suites; verify existing GitHub Actions definitions.
- [ ] Review dependency vulnerabilities and migration compatibility; no unexplained critical skipped or flaky tests.
- [ ] Run complete affected regression suite after fixes; revalidate earlier results invalidated by changes.
- [ ] Review diffs, preserve unrelated work and document release candidate frontend/backend SHAs.
- [ ] Record local test evidence; remote CI status is separate and cannot be assumed from local success.
- [ ] Commit verified fixes and appropriate documentation locally to `main` without pushing.
- [ ] Prepare a versioned deployment and rollback plan; request explicit deployment authorization only after local release gates pass.

## 26. QA-20 — Production release preparation and external acceptance

These are separate from local QA. For each external check record the exact procedure/command, expected output, actual evidence, required access, responsible person and whether it blocks pilot release. Use read-only inspection where possible; do not mutate Railway without authorization. Test only authorized synthetic Client Demo records in deployed acceptance.

### 26.1 Railway and deployment

- [ ] Actual deployed frontend/backend SHAs match the approved candidate; required remote CI checks pass.
- [ ] Production builds, environment configuration, database connection, authentication, HTTPS/domain, CORS, cookies and debug disabled verified.
- [ ] Health endpoints, restart behavior, capacity and database connection limits verified.
- [ ] Required scheduler, queues/background jobs, notification delivery and failure handling work without developer manual commands.
- [ ] Persistent attachment storage verified across authorized restart/redeploy; do not assume filesystem writes imply persistence.
- [ ] Deployment migrations verified against production-like restored schema, safe rollback/forward recovery plan, maintenance window if needed.
- [ ] Authenticated deployed smoke test for each critical role and workflow.

### 26.2 Backup and disaster recovery

- [ ] Automated database and required attachment backups configured; frequency, retention, access security documented.
- [ ] Restore a backup to a separate isolated database/storage destination; never overwrite active production.
- [ ] Verify restored bookings, staff, folios, journals, deposits, liabilities and attachments with reconciliation.
- [ ] Test application rollback and migration recovery safely; account for irreversible migrations and compatibility of older app versions.
- [ ] Document measured Recovery Point Objective (RPO) and Recovery Time Objective (RTO).
- [ ] Proposed initial goals: RPO ≤ 1 hour and RTO ≤ 4 hours, subject to business approval and actual service capabilities.
- [ ] Document manual hotel operations, transaction capture and controlled reconciliation during outage.

A configured backup is not considered verified until a successful restoration is evidenced.

### 26.3 Monitoring and operational support

- [ ] Grafana Cloud logs, error rates, uptime, database health, failed jobs, latency and resource/storage alerts.
- [ ] Financial integrity monitoring and backup failure alerts; alert delivery to responsible administrator tested.
- [ ] Logs provide diagnostic context without exposing secrets or guest data.
- [ ] Monitoring persists through deployment; incident response and escalation runbook documented.
- [ ] Actual push delivery and background scheduling verified, including eligible device behavior and revocation.

### 26.4 Onboarding, privacy, tax and actual employee acceptance

- [ ] Hotel setup, receptionist, housekeeping, cashier, manager and Daily Closing operating guides.
- [ ] Data migration, initial rooms/rates, opening guest balances/deposits, cashier balances and outstanding liabilities verified.
- [ ] Support contacts, incident procedure, customer export/offboarding and emergency manual procedures.
- [ ] Privacy policy, terms of service, applicable Philippine data privacy and tax/invoicing obligations reviewed by appropriate qualified people.
- [ ] Accounting policies and legally required invoice/receipt capabilities verified where applicable; do not claim tax compliance solely from VAT calculation tests.
- [ ] Actual hotel employee UAT, physical device testing, management/accounting sign-off and pilot authorization.

## 27. Defect severity and remediation process

| Severity | Examples | Release treatment |
|---|---|---|
| P0 — Critical | Financial corruption, lost/duplicate payments, double bookings, cross-tenant exposure, authentication bypass, unrecoverable data loss, system unavailable | Mandatory fix and verified retest |
| P1 — High | Cannot check in/out, resolve cashier discrepancy or close business date; incorrect balances/reports; critical housekeeping unavailable; backup recovery failure | Mandatory fix and verified retest |
| P2 — Medium | Operational inconvenience with safe workaround, confusing navigation, noncritical reporting/notification defect | Document impact, workaround and acceptance |
| P3 — Low | Cosmetic inconsistencies, optional enhancements | Document and prioritize later |

For every defect: reproduce → determine correct business behavior → identify root cause → implement smallest reliable fix → add regression test → run targeted tests → verify UI/API/database impact → update tracker → review side effects → commit locally. Never downgrade severity to pass release gates. Do not introduce unrelated refactors or features.

## 28. Release gates and final decision

### Local release candidate

- [ ] Zero open P0/P1 defects; mandatory local critical scenarios PASS with evidence.
- [ ] Financial integrity and cashier discrepancy resolution pass; no lost/duplicate payments, double bookings, orphaned/unbalanced journals or tenant leaks.
- [ ] All seven simulated business dates close correctly.
- [ ] Required local builds, regression tests, PostgreSQL/MySQL compatibility and critical mobile workflows pass.
- [ ] Release candidate SHAs, configuration assumptions and production verification gaps documented.
- [ ] Remaining P2/P3 issues have documented acceptable workarounds or agreed treatment.

### Controlled pilot release

- [ ] Local gates passed and remote CI/deployed authenticated acceptance verified.
- [ ] Railway health, required background processing, monitoring, persistent storage, backup restoration and rollback/recovery verified.
- [ ] First hotel onboarding, opening balances, staff training, support and emergency procedures ready.
- [ ] Required privacy/accounting/regulatory and hotel management approvals obtained.
- [ ] No unresolved mandatory infrastructure or critical acceptance gaps.

### General production release

- [ ] Controlled pilot gates passed.
- [ ] At least seven actual operating days at the first hotel monitored and reconciled (proposed minimum; extend if needed).
- [ ] Real employee acceptance and management sign-off obtained; pilot defects fixed and retested.
- [ ] Capacity and operational support appropriate for additional hotels verified.

Select exactly one decision:

- **LOCAL NO-GO:** Mandatory local tests remain unresolved, failed or blocked.
- **LOCAL GO — READY FOR DEPLOYED ACCEPTANCE:** Local gates pass; external/deployed verification remains.
- **GO — CONTROLLED HOTEL PILOT:** Local and required deployed/infrastructure gates pass, with management approval for a limited real-hotel pilot.
- **GO — GENERAL PRODUCTION:** All technical, infrastructure and real-hotel operational acceptance gates pass.

Do not issue a general production GO solely from local testing or green automated suites. If local gates pass but a mandatory external gate is blocked, retain LOCAL GO only and explicitly state production/pilot remains NO-GO.

## 29. Final executive report format

Include:

1. Release decision and specific evidence supporting it.
2. Total scenarios and counts by status; automated suites and results; defects found/fixed/open by severity.
3. Frontend/backend candidate SHAs; deployed SHAs if verified; environment and test limitations.
4. Financial reconciliation results, including independent expected/actual differences.
5. Seven-day simulation results by date; closing and carry-forward balances.
6. Security/tenant isolation, UX/mobile, performance, infrastructure, monitoring and backup findings.
7. Every unresolved issue: impact, evidence, owner, next action, release-blocking status.
8. Separate remaining work Codex can do independently, developer/access-dependent work, actual hotel employee/management work, and professional accounting/privacy/regulatory review.
9. Exact next action and required authorization, if any.

## 30. First real hotel pilot operating plan

Start with one hotel, not a broad rollout. Validate room inventory, rates, opening balances and deposits. Train all relevant staff and agree emergency manual procedures. Monitor errors and reconcile guest folios, cashier balances, revenue and business closing daily. Record employee feedback, escalation owner and rollback criteria. Pause or roll back using the approved plan if critical financial, security or operational failure occurs. Complete the actual operating period and sign-offs before expanding to more hotels.

## 31. Start execution now

Begin with QA-00 and QA-01. Inspect both repositories, previous reports and environment configuration. Create the persistent tracker, establish isolated QA databases, execute baseline tests and record the results. Continue through the phases, fixing confirmed defects and adding regression evidence. Do not stop at a proposed plan. Do not push or deploy until explicitly authorized.

If a tool, credential or service is unavailable, record a specific blocker and continue independent tasks. Update the tracker before ending each session so the next session can resume without repeating verified work unnecessarily.

### Resume prompt for a new Codex session

```text
Continue Friendship On Hotel PMS production readiness QA using
FRIENDSHIP-ON-HOTEL-PMS-GO-LIVE-QA.md as the master specification.
Read QA-PROGRESS.md, QA-MASTER-CHECKLIST.md, the defect register,
financial integrity report, and previous test evidence. Identify the
first incomplete or invalidated phase and continue executing tests,
fixing confirmed defects and adding regression coverage. Preserve
existing changes, use isolated synthetic QA data, and commit verified
changes locally to main. Do not push or deploy without authorization.
Update the persistent tracker with results, evidence, and next action.
Do not repeat completed tests unnecessarily unless changes invalidate
their results. Continue independent work when a genuine blocker occurs.
```

## 32. Phase progress index

- [ ] QA-00 — Local environment and isolation
- [ ] QA-01 — Baseline builds and tests
- [ ] QA-02 — Authentication, tenancy and security
- [ ] QA-03 — Hotel onboarding
- [ ] QA-04 — Bookings and availability
- [ ] QA-05 — Front desk lifecycle
- [ ] QA-06 — Housekeeping and maintenance
- [ ] QA-07 — Billing and payments
- [ ] QA-08 — Cashier reconciliation
- [ ] QA-09 — Expenses and payables
- [ ] QA-10 — Cancellation and no-show accounting
- [ ] QA-11 — Daily Closing and business date
- [ ] QA-12 — Financial integrity
- [ ] QA-13 — Reports and dashboards
- [ ] QA-14 — Messaging and notifications
- [ ] QA-15 — Desktop and mobile usability
- [ ] QA-16 — Concurrency and recovery
- [ ] QA-17 — Seven-day simulation
- [ ] QA-18 — Performance and scalability
- [ ] QA-19 — Final local regression and release candidate
- [ ] QA-20 — Production release preparation and deployed verification
- [ ] First real hotel pilot and actual employee acceptance
