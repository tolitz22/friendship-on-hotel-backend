# Seven-day simulation

Run `QA-20261130-01` is **IN PROGRESS**. The carry-forward cashier and closing regression has executed. The full hotel simulation remains open.

`php artisan test tests/Feature/SevenBusinessDayClosingTest.php --no-ansi` passed with 222 assertions on SQLite in 2.00 seconds, PostgreSQL 16.11 in 17.47 seconds and MySQL 8.4.13 in 243.12 seconds. The engine timings include migrations. The test simulated seven business dates with one hotel, front-desk cashier, housekeeping employee, and independent manager. It used the application API for setup, booking, check-in, checkout, cashier, payables, review and close actions. State carried forward within the run. The test advances the simulated wall clock and verifies the business clock advances only after the close endpoint succeeds.

| Simulated date | Expected drawer | Count | Independently verified journal debits and credits | Next business date |
|---|---:|---:|---:|---|
| 2026-12-01 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-02 |
| 2026-12-02 | ₱1,620.00 | ₱1,620.00 | ₱0.00 each | 2026-12-03 |
| 2026-12-03 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-04 |
| 2026-12-04 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-05 |
| 2026-12-05 | ₱450.00 | ₱425.00 | ₱545.00 each | 2026-12-06 |
| 2026-12-06 | ₱500.00 | ₱512.00 | ₱12.00 each | 2026-12-07 |
| 2026-12-07 | ₱5,030.00 | ₱5,030.00 | ₱0.00 each | 2026-12-08 |

On day 1 the manager configured the catalogue and checked in a ₱1,120 walk-in. On day 2 checkout was rejected at zero and partial payment. The test replayed the partial receipt and then paid the remainder. The housekeeper claimed the linked turnover task, retrieved saved checklist progress, completed cleaning, and performed final inspection. Readiness became advisory only after inspection.

On day 3 front desk checked in a second stay, quoted and saved an extra ₱1,120 night, and added a replay-safe ₱50 incidental. On day 5 a ₱50 drawer-paid expense lowered expected cash. Six journals that day cover the expense, supplier bill and partial payment, employee claim and partial reimbursement, and shortage. The final ledger retained ₱120 in supplier liabilities and ₱50 in employee liabilities, independently matched to the payable reports.

On day 6 the manager attempted a transfer while the destination had a dated inventory block. The transfer succeeded after explicit release and inspection and generated one cleaning task for the old room. On day 7 front desk received ₱4,530 for the extended stay. Checkout moved forward after payment and linked turnover to the destination room. The total retained cash across both stays was ₱5,650 over three distinct receipts. A future reservation retained two booked nights totaling ₱2,240.

The exact seven close dates and clock version 7 persisted within the fixture. Every duplicate close was rejected. The full QA-17 gate still requires early arrival, groups, deposits, cancellation and no-show accounting, recovery, and the complete end-of-week reconciliation.
