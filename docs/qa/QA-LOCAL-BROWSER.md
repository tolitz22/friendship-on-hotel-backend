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
