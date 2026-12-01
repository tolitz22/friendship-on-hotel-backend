# Local cookie-session acceptance

Run `QA-20261130-01` used a dedicated PostgreSQL 16 database named `foh_qa_browser` on loopback port 55432. Before applying migrations, verify that the Laravel connection and the database server both report that name. Keep it separate from the engine-suite database, which is wiped before each test file.

1. Migrate the empty browser database with `php artisan migrate --force`. Run `php artisan hotel:create` twice, with names `QA-20261130-01 Property A` and `QA-20261130-01 Property B`. The test expects IDs 1 and 2 in that order.
2. Provision `qa-a@example.test` as the admin of Property A and a distinct synthetic admin for Property B. Use `php artisan hotel:bootstrap-admin <hotel-id> <email>` from an interactive console. During the recorded run, Windows could not supply both console prompts over a pipe, so the two initial users and memberships were provisioned through the Laravel models in one transaction after checking `current_database()`. Keep the synthetic password in the local shell only.
3. Configure the API process with `APP_ENV=local`, `APP_DEBUG=false`, `SPA_SESSION_ENABLED=true`, `SANCTUM_STATEFUL_DOMAINS=127.0.0.1:5186`, `FRONTEND_ORIGINS=http://127.0.0.1:5186`, `SESSION_DRIVER=database`, `SESSION_COOKIE=foh_qa_browser_session`, `SESSION_SECURE_COOKIE=false`, `APP_URL=http://127.0.0.1:8186`, `MAIL_MAILER=array`, and `QUEUE_CONNECTION=sync`. Use an application key dedicated to the local environment. Use a host-only session cookie.
4. Start Laravel on `127.0.0.1:8186`. On Windows, the PHP development server worked from `public` using `php -S 127.0.0.1:8186 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`.
5. Start the frontend with `VITE_DATA_SOURCE=api`, `VITE_AUTH_MODE=cookie`, and `VITE_API_URL=http://127.0.0.1:8186/api/v1`, using `npm.cmd run dev -- --host 127.0.0.1 --port 5186 --strictPort`.
6. Set `PMS_STAGING_URL=http://127.0.0.1:5186`, `PMS_STAGING_READ_ONLY=1` and `FOH_QA_BROWSER_PASSWORD` in the Playwright process. Run `npm.cmd run test:e2e:staging -- local-cookie-session`.

Expected result is two passing Chromium tests. The session case observes real API responses for CSRF bootstrap, sign-in, session restoration, property scope, and logout. The responsive case verifies a successful property API read on Front Desk, Guest Billing, Cashier Shifts and Daily Closing, then checks each workspace for horizontal page overflow at 360, 390, 430, 768, 1024 and 1440px. Both passed together in 10.5 seconds on frontend commit `3580a09`. This measures layout for these four manager workspaces. The remaining page, role, and task coverage is tracked in QA-15.

The fixture remains available across test runs and the browser creates a fresh context each time. Run from a newly provisioned disposable database to restore the original IDs and actors if the fixture is changed. Browser screenshots, traces, and video are disabled for this read-only suite.

## Mobile cashier workflow

With the same fixture and servers running, set `FOH_QA_LOCAL_WRITES=isolated-fixture` and supply the synthetic password in `FOH_QA_BROWSER_PASSWORD`. From the frontend repository run `npx.cmd playwright test --config=playwright.local-write.config.ts`. The test verifies the API origin and property name before opening a drawer and finishes by submitting a balanced count. Each successful run leaves a new reconciled synthetic shift in the fixture.

The test passed at 390px on frontend commit `3762dfd`. It verified that expected cash stays hidden before the count, the confirmation is required, and the cashier returns to the drawer after reconciliation with no page overflow. A separate PostgreSQL query matched the opening, expected and counted cash at 51,234 centavos with zero variance and status `reconciled` for shift 2. Playwright saved the synthetic screenshot in the ignored `test-results` folder as `reconciled-mobile-drawer.png`.

## Receptionist onboarding and permissions

With the same write opt-in and fixture running, use `npx.cmd playwright test --config=playwright.local-write.config.ts staff-onboarding`. It verifies the property before creating each uniquely named synthetic receptionist through the staff API. The browser then changes the temporary password and confirms session revocation, access to the 390px front-desk workspace after signing in again, HTTP 403 for manager Daily Closing, and HTTP 404 for Property B.

The test passed in 10.5 seconds on frontend `d313a3f`. The first attempt returned HTTP 500 before provisioning because the local PostgreSQL container was stopped. After restarting the named QA container, a database query confirmed that the preexisting six users, reservation, and two shifts survived. The new browser run then completed successfully.

## Messaging and attachment recovery

From the backend repository, set `FOH_QA_LOCAL_WRITES=isolated-fixture` and load `DB_USERNAME` and `DB_PASSWORD` for the named loopback QA PostgreSQL container. On Windows, set `FOH_QA_PHP_BINARY` from `php -r 'echo PHP_BINARY;'` if the shell selects PHP through a batch wrapper. Run `node scripts/qa-local-message-recovery.mjs`. It checks the database and both named QA properties before creating uniquely identified synthetic accounts, uses a dedicated Laravel process on port 8191 with delivery disabled, restarts that process, and revokes its temporary API tokens. The 8186 browser API process remains available throughout.

For the browser follow-up, generate a fresh UUID in `FOH_QA_MESSAGE_RUN` and a synthetic password in `FOH_QA_MESSAGE_PASSWORD` before running the backend probe. Copy the emitted conversation ID into `FOH_QA_MESSAGE_CONVERSATION`. Keep the three variables and the local write opt-in in the same shell, then run `npx.cmd playwright test --config=playwright.local-write.config.ts staff-message-recovery` from the frontend. The generic local-write suite skips this scenario when all three variables are absent.

The dedicated restart probe passed multiple times. Run `7d07b14a-7bfc-4e54-934a-2b273b827ea0` wrote attachment 5 in conversation 9. After restart, the recipient retrieved identical bytes and the sender replayed the same message ID. The stored attachment SHA-256 was `c3b346426ef106ca46a8457055a2e8600cf5e78b92ec7f9272bdbdcf4b8bcd68`. Cross-hotel attempts returned 404, an unauthenticated request returned 401, and marking the message read changed the unread count from one to zero.

The 390px browser test passed twice, most recently in 11.5 seconds on frontend `22564f1`. Laravel committed the first send before the browser lost the response. The retry kept the same client ID. A separate receptionist session came back online, received an alert on Front Desk, followed the conversation link, cleared unread, and downloaded the exact PDF bytes. An independent PostgreSQL query on conversation 9 counted two messages, two distinct client IDs, and two attachments after the combined API and browser runs. Both conversation members had the latest read marker. Browser delivery in this drill used poll and reconnect behavior with the external realtime provider disabled.

## Desktop cashier and housekeeping roles

Run `npm.cmd run test:e2e:staging -- cashier-shift-roles-readonly housekeeping-roles-readonly` with the loopback URL and read-only opt-in above. Supply `PMS_STAGING_ADMIN_EMAIL`, `PMS_STAGING_FRONT_DESK_EMAIL`, and `PMS_STAGING_HOUSEKEEPING_EMAIL` and their corresponding `_PASSWORD` variables for three separate synthetic accounts. To exercise populated states, prepare an open manager drawer and a past-due task assigned to the housekeeper through the local API. Set `PMS_STAGING_HOUSEKEEPING_TASK_ID` to require that exact task in the browser checks.

The first run reached the real role workspaces but all six assertions failed against outdated navigation or task controls. Frontend `d986f1a` updated the smoke tests to use More operations, the current task queue and task details. All six passed in 24.3 seconds against local Laravel/PostgreSQL. The manager could see a separate cashier review queue and the count-confirmation guard, while front desk saw personal shift history without the review controls. The manager could open task assignment controls, while the assigned employee could locate and inspect the task without permission to assign it. The overdue task displayed its status.

The run `c943e17dda64` seeded task 2 and shift 3. PostgreSQL confirmed that task 2 was still `todo` at revision 1 with only its creation event. The setup script closed the seeded shift after browser checks. Its opening float, expected and counted cash were all 50,117 centavos, with zero variance, no receipts and reconciled status. These checks exercised browsing and form guards. Operational checkout, manager disposition and housekeeping writes remain separate browser acceptance work.

## Mobile Daily Closing

Use a fresh synthetic property named `QA-20261130-01 Closing <run>`, with an Asia/Manila timezone and one active manager `qa-closing-<run>@example.test`, in the same local browser database. Use a new 12-character hexadecimal run value and a synthetic password. Set `FOH_QA_CLOSING_RUN`, `FOH_QA_CLOSING_HOTEL`, `FOH_QA_CLOSING_PASSWORD`, and `FOH_QA_LOCAL_WRITES=isolated-fixture`. Run `npx.cmd playwright test --config=playwright.local-write.config.ts daily-closing`. The browser checks the fixture identity and scopes API requests to loopback and the exact property before initializing its financial clock.

Frontend `efb4ece` passed at 390px in 16.6 seconds. The manager initialized the previous hotel-local date, opened a drawer, and followed the shift-specific blocker from Daily Closing. Submitting the balanced count removed the blocker. The manager recorded the preflight review and could close only after entering the exact date and confirming the action. The browser preserved the closed date for review and navigated to the new current date on request.

Independent PostgreSQL queries for hotel 4, run `853e264231c9`, found one completed close for November 30 with zero posted journals, one reviewed preflight, and clock version 1 on December 1. Shift 4 had 50,421 centavos of opening, expected and counted cash with zero variance. The journal-bearing closing workflow is covered separately by the seven-day test. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)
