# Seven-day simulation

Run `QA-20261130-01` is **IN PROGRESS**. The carry-forward cashier and closing regression has executed. The full hotel simulation remains open.

`php artisan test tests/Feature/SevenBusinessDayClosingTest.php --no-ansi` passed with 179 assertions on SQLite in 2.44 seconds, PostgreSQL 16.11 in 32.53 seconds and MySQL 8.4.13 in 259.09 seconds. The engine timings include migrations. The test simulated seven business dates with one hotel, front-desk cashier, housekeeping employee, and independent manager. It used the application API for setup, booking, check-in, checkout, cashier, payables, review and close actions. State carried forward within the run. The test advances the simulated wall clock and verifies the business clock advances only after the close endpoint succeeds.

| Simulated date | Expected drawer | Count | Independently verified journal debits and credits | Next business date |
|---|---:|---:|---:|---|
| 2026-12-01 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-02 |
| 2026-12-02 | ₱1,620.00 | ₱1,620.00 | ₱0.00 each | 2026-12-03 |
| 2026-12-03 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-04 |
| 2026-12-04 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-05 |
| 2026-12-05 | ₱450.00 | ₱425.00 | ₱545.00 each | 2026-12-06 |
| 2026-12-06 | ₱500.00 | ₱512.00 | ₱12.00 each | 2026-12-07 |
| 2026-12-07 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-08 |

On day 1 the manager configured the catalogue and checked in a ₱1,120 walk-in. On day 2 checkout was rejected at zero and partial payment. The test replayed the partial receipt, paid the remainder and verified that only two receipts and one linked turnover task persisted. On day 5 a ₱50 drawer-paid expense lowered expected cash. Six journals that day cover the expense, supplier bill and partial payment, employee claim and partial reimbursement, and shortage. The final ledger retained ₱120 in supplier liabilities and ₱50 in employee liabilities, independently matched to the payable reports. A future reservation retained two booked nights totaling ₱2,240.

The exact seven close dates and clock version 7 persisted within the fixture. Every duplicate close was rejected. The full QA-17 gate still requires the other day-by-day cases, including deposits, completed housekeeping and readiness, early arrival, group stays, transfers and extensions, cancellation and no-show, recovery, and the complete end-of-week reconciliation.
