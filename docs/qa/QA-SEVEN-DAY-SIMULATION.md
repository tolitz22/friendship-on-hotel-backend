# Seven-day simulation

Run `QA-20261130-01` is **IN PROGRESS**. The carry-forward cashier and closing regression has executed. The full hotel simulation remains open.

`php artisan test tests/Feature/SevenBusinessDayClosingTest.php --no-ansi` passed on in-memory SQLite with 127 assertions in 2.03 seconds. The test simulated seven business dates with a single hotel, front-desk cashier and independent manager. It called the application's initialization, cashier, review and close endpoints. All state carried forward within the run. The test advances the simulated wall clock and verifies the business clock advances only after the close endpoint succeeds.

| Simulated date | Expected drawer | Count | Independently verified journal debits and credits | Next business date |
|---|---:|---:|---:|---|
| 2026-12-01 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-02 |
| 2026-12-02 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-03 |
| 2026-12-03 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-04 |
| 2026-12-04 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-05 |
| 2026-12-05 | ₱500.00 | ₱475.00 | ₱25.00 each | 2026-12-06 |
| 2026-12-06 | ₱500.00 | ₱512.00 | ₱12.00 each | 2026-12-07 |
| 2026-12-07 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-08 |

The exact seven close dates and clock version 7 persisted within the fixture. Every duplicate close was rejected. The test covers the drawer and clock portions only. The full QA-17 gate still requires the master specification's day-by-day booking, guest lifecycle, housekeeping, cancellation, no-show, payables, recovery, and end-of-week balance scenarios.
