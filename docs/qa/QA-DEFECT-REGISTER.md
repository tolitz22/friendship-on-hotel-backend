# QA defect register

| ID | Severity | Reproduction and actual result | Expected | Root cause / action | Retest |
|---|---:|---|---|---|---|
| QA-DEF-001 | P0 | `composer audit --locked` reports five Symfony advisories in HTTP kernel, routing and mailer | No actionable production dependency advisory | Updated the affected lockfile packages and their required dependencies | Passed audit and the full SQLite suite. See the commit containing this record. |
| QA-DEF-002 | P0 | `npm audit --audit-level=high` reports two critical tinypool advisories and one moderate Vitest mocker issue | No high/critical development-chain advisory in release tooling | Updated Vitest to 5.1.2 and corrected the room-rack component assertion, frontend `0f19006` | Passed audit, typecheck, 430 unit tests, build and mock browser suite |
| QA-DEF-003 | P2 | Running Playwright creates untracked `test-results/` traces/videos | Generated evidence/session artifacts excluded from Git | Added `test-results/` and `playwright-report/` to frontend `.gitignore`, frontend `0f19006` | Verified clean Git status after browser artifact creation |
| QA-DEF-004 | P2 | `vendor/bin/pint --test` flags broad formatting and line-ending drift | Style gate clean if treated as required | Determine authoritative CI scope; avoid a release-wide mechanical rewrite until functional fixes settle | Pending |
| QA-DEF-005 | P1 | After installing Chromium, mock Playwright had 22 failures, including housekeeping and mobile scenarios | Browser suite passes except documented intentional skips | Aligned tests with the start-cleaning, autosave, and mobile drawer flows. Fixed a CSS override that reduced the primary housekeeping action from 52px to 48px, frontend `0f19006`. | Passed full matrix with 128 passes and 54 project/viewport skips |
| QA-DEF-006 | P2 | Four push transport tests fail at VAPID key generation with this Windows PHP/OpenSSL installation | Transport fixture executes independently of ephemeral key generation | Replaced runtime key generation with a synthetic test-only key pair. See the commit containing this record. | Four tests and 13 assertions passed, also covered by the full SQLite suite |

No severity has been downgraded to improve release status.
