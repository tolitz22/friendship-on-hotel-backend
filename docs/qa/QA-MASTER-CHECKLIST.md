# QA master checklist

Run `QA-20261130-01`. Status vocabulary follows the master specification. Counts are by the rows below and are not a readiness percentage.

| ID | Module | Priority | Preconditions / fixture | Expected | Actual / evidence | Status | Environment / command | Defect |
|---|---|---:|---|---|---|---|---|---|
| QA00-001 | Repository inspection | P0 | Both local repositories | Branch, changes, history and instructions captured | Backend `main` matched origin with supplied QA spec untracked; frontend clean; instructions read | PASS | Local; Git inspection; backend `6c8a6ef`, frontend `2dc8285` | — |
| QA00-002 | Toolchain | P0 | Local executables | Supported versions identified | PHP, Composer, Node, npm, SQLite and both isolated database engines available | PASS | Local version commands | — |
| QA00-003 | PostgreSQL isolation | P0 | Dedicated non-production DB | Named QA DB verified before migrations | Verified PostgreSQL 16.11 and disposable databases | PASS | Loopback port 55432 | — |
| QA00-004 | MySQL isolation | P0 | MySQL 8.4/InnoDB | Named QA DB verified before migrations | Verified MySQL 8.4.13 and disposable database | PASS | Loopback port 53306 | QA-BLK-001 |
| QA00-005 | Deterministic two-hotel fixture | P0 | Isolated migrated DB | Unique synthetic roles/data for two hotels | Two durable synthetic hotels and distinct admins. Property A has an additional admin plus front desk, housekeeping and maintenance accounts, and one priced booking. Role session acceptance pending. | IN PROGRESS | Local | — |
| QA00-006 | Browser evidence safety | P1 | Playwright installed | Generated state/artifacts not tracked | Missing ignore entries found and fixed; local artifacts retained | PASS | Frontend `.gitignore` | QA-DEF-003 |
| QA01-001 | Backend SQLite suite | P0 | Dependencies installed | Full suite passes; skips explained | 755 passed, 7,306 assertions, one opt-in skip separately covered and one Windows symlink warning | PASS | `php artisan test` | — |
| QA01-002 | Backend syntax | P0 | PHP files | Zero syntax failures | 548 files checked with zero failures | PASS | `php -l` | — |
| QA01-003 | Backend formatting | P2 | Pint | Zero deviations | Broad baseline drift | FAIL | `vendor/bin/pint --test` | QA-DEF-004 |
| QA01-004 | Backend dependency audit | P0 | Composer lock | No actionable high-risk advisory | Five initial Symfony advisories cleared after lockfile update | PASS | `composer audit --locked` | QA-DEF-001 |
| QA01-005 | Frontend type/unit/build | P0 | Node dependencies | All pass | Typecheck and build passed. 430 tests across 94 files. | PASS | npm scripts | — |
| QA01-006 | Frontend dependency audit | P0 | npm lock | No high/critical advisory | Zero vulnerabilities after updating Vitest | PASS | `npm audit --audit-level=high` | QA-DEF-002 |
| QA01-007 | Mock browser suite | P1 | Chromium installed | Suite passes, intentional skips explained | 128 passed and 54 intentional viewport/project skips | PASS | `npm run test:e2e` | QA-DEF-005 |
| QA01-008 | PostgreSQL clean migration | P0 | QA00-003 | All migrations apply | All migrations applied | PASS | PostgreSQL 16.11 | — |
| QA01-009 | MySQL clean migration | P0 | QA00-004 | All migrations apply on MySQL 8.4 | All migrations applied | PASS | MySQL 8.4.13 | QA-BLK-001 |
| QA02-001 | Authentication and tenant regression | P0 | Backend suite | Auth and Hotel A/B isolation pass | SQLite auth tests and real cookie checks passed. Receptionist rotated the initial password, lost the old session, and was denied manager Daily Closing and Property B. Broader role and access matrix pending. | IN PROGRESS | PHPUnit and local Playwright | — |
| QA03-001 | Hotel onboarding | P0 | Persistent synthetic DB | Supported setup workflow completes | Real API created the property fixtures and operational setup. Browser verified the first sign-in and required password change for a new receptionist. Other onboarding scenarios remain open. | IN PROGRESS | Loopback API, PostgreSQL and local Playwright | — |
| QA04-001 | Booking and inventory | P0 | QA fixture | Supported booking/collision cases pass | Real API safely replayed a two-night booking. Both engines passed last-room and group races. Remaining acceptance workflows are tracked in the master specification. | IN PROGRESS | PHPUnit, loopback API and dual-engine probes | — |
| QA05-001 | Front desk lifecycle | P0 | QA fixture | Supported lifecycle succeeds | Seven-day API simulation verified early arrival, extension, transfer, group arrivals and paid checkout. Both engines passed duplicate checkout race. Live front desk browser lifecycle remains open. | IN PROGRESS | PHPUnit and dual-engine probes | — |
| QA06-001 | Housekeeping/maintenance | P1 | QA fixture/browser | Supported task workflows pass | Mock browser and seven-day API turnover passed. Both engines permit exactly one simultaneous cleaning and inspection. Real browser role workflow and remaining maintenance checks are open. | IN PROGRESS | PHPUnit, Playwright and dual-engine probes | QA-DEF-005 |
| QA07-001 | Billing/payments | P0 | Financial fixture | Ledger/payment invariants pass | Automated coverage observed passing; full reconciliation pending | IN PROGRESS | PHPUnit | — |
| QA08-001 | Cashier reconciliation | P0 | Synthetic balanced/variance shifts | Balanced, shortage and overage controls pass | ₱25 shortage and ₱12 overage passed in API feature tests with exact journal lines. Real loopback API and PostgreSQL agreed on a ₱500 balanced admin drawer. Real browser disposition and operation races pending. | IN PROGRESS | PHPUnit, loopback API and PostgreSQL | — |
| QA09-001 | Expenses/payables | P0 | Financial fixture | Expense/liability workflows reconcile | Relevant automated tests observed passing; independent reconciliation pending | IN PROGRESS | PHPUnit | — |
| QA10-001 | Cancellation/no-show | P0 | Financial fixture | Supported policy and journals pass | Not started | NOT STARTED | — | — |
| QA11-001 | Daily Closing | P0 | Seven-day fixture | Each date closes exactly once | Unit/integration coverage observed; simulation pending | IN PROGRESS | PHPUnit | — |
| QA12-001 | Financial integrity | P0 | Persistent synthetic hotel | Diagnostics and independent totals reconcile | Automated diagnostics observed; persistent run pending | IN PROGRESS | PHPUnit/CLI | — |
| QA13-001 | Reports | P1 | Synthetic known totals | Reports match independent expectations | Not started | NOT STARTED | — | — |
| QA14-001 | Messaging/push/storage | P1 | Safe local doubles | Auth, ordering, retry and storage behavior pass | Not started | NOT STARTED | — | — |
| QA15-001 | Desktop/mobile UX | P1 | Browser viewports | Critical workflows usable | Mock matrix, cookie smoke, 390px real cashier workflow, and four live manager workspaces at all six widths passed. Other live pages, roles and workflows remain open. | IN PROGRESS | Playwright | QA-DEF-005 |
| QA16-001 | Dual-engine concurrency/recovery | P0 | PostgreSQL/MySQL QA DBs | Real lock/race tests pass | Both row-lock tests and 29 race commands passed per engine, including cash/checkout overlap, turnover and enforced check-in versus room-impact maintenance. Other readiness races, contention measurements and broader recovery remain open. | IN PROGRESS | Local engines | QA-BLK-001, QA-DEF-008 |
| QA17-001 | Seven-day simulation | P0 | Persistent synthetic hotel | Seven legitimate closes/reconciliations | 279 assertions passed. Added the priced early arrival with reviewed extra room-night charge and subsequent paid checkout. Remaining master scenarios are open. | IN PROGRESS | SevenBusinessDayClosingTest on SQLite, PostgreSQL and MySQL | — |
| QA18-001 | Local performance | P1 | Isolated workloads | Measurements recorded, no integrity loss | Latest four-worker read sample met the proposed p95 at 20 hotels. Mixed-operation and independent-session workloads remain open. | IN PROGRESS | QA-LOCAL-PERFORMANCE.md | QA-DEF-007 |
| QA19-001 | Final local regression | P0 | Earlier gates complete | All mandatory local gates pass | Not started | NOT STARTED | — | — |
| QA20-001 | Deployed/external acceptance | P0 | Explicit authorization/access | External evidence collected | No deployment authorization; deliberately untouched | BLOCKED | Railway/Grafana/professional UAT | QA-BLK-002 |

## Status counts

PASS 13; FAIL 1; BLOCKED 1; IN PROGRESS 15; NOT STARTED 4; N/A 0.
