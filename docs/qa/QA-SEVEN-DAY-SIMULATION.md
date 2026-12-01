# Seven-day simulation

Run `QA-20261130-01` is **IN PROGRESS**. The carry-forward cashier and closing regression has executed. The full hotel simulation remains open.

`php artisan test tests/Feature/SevenBusinessDayClosingTest.php --no-ansi` passed with 531 assertions on SQLite in 2.91 seconds, PostgreSQL 16.11 in 22.26 seconds and MySQL 8.4.13 in 121.80 seconds. The engine timings include migrations. The test simulated seven business dates with one hotel, a front-desk cashier, a housekeeping employee, and two managers. It used the application API for setup, booking, check-in, checkout, cashier, payables, review and close actions. State carried forward within the run. The test advances the simulated wall clock and verifies the business clock advances only after the close endpoint succeeds.

| Simulated date | Expected drawer | Count | Independently verified journal debits and credits | Next business date |
|---|---:|---:|---:|---|
| 2026-12-01 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-02 |
| 2026-12-02 | ₱1,620.00 | ₱1,620.00 | ₱0.00 each | 2026-12-03 |
| 2026-12-03 | ₱500.00 | ₱500.00 | ₱0.00 each | 2026-12-04 |
| 2026-12-04 | ₱500.00 | ₱500.00 | ₱4,200.00 each | 2026-12-05 |
| 2026-12-05 | ₱2,690.00 | ₱2,665.00 | ₱545.00 each | 2026-12-06 |
| 2026-12-06 | ₱745.00 | ₱757.00 | ₱42.00 each | 2026-12-07 |
| 2026-12-07 | ₱13,760.00 | ₱13,760.00 | ₱0.00 each | 2026-12-08 |

On day 1 the manager configured the catalogue and checked in a ₱1,120 walk-in. On day 2 checkout was rejected at zero and partial payment. The test replayed the partial receipt and then paid the remainder. The housekeeper claimed the linked turnover task, retrieved saved checklist progress, completed cleaning, and performed final inspection. Readiness became advisory only after inspection.

On day 3 front desk checked in a second stay, quoted and saved an extra ₱1,120 night, and added a replay-safe ₱50 incidental. It created a two-room group with a replay-safe request, then checked in one member. On day 4 the second member arrived and the group became fully checked in. The manager cancelled a separate unpaid future stay and verified a single ₱1,120 credit with no payment record or refund. On day 5 a ₱50 drawer-paid expense lowered expected cash. Six journals that day cover the expense, supplier bill and partial payment, employee claim and partial reimbursement, and shortage. The final ledger retained ₱120 in supplier liabilities and ₱50 in employee liabilities, independently matched to the payable reports.

On day 6 the manager attempted a transfer while the destination had a dated inventory block. The transfer succeeded after explicit release and inspection and generated one cleaning task for the old room. Front desk accepted a ₱230 installment for the extended stay, with ₱250 tendered and ₱20 change. A retry with the expired bearer token returned 401. A fresh staff token retrieved the original receipt on replay. On day 7 front desk received the remaining ₱4,300 for the extended stay and ₱4,480 per group room. Checkout moved forward after payment and linked turnover to each actual departure room. The group progressed from partially checked out to checked out.

The day 3 early arrival rejected both direct check-in and the ordinary early-arrival approval request for the priced stay. A manager previewed and saved a priced amendment that added one ₱1,120 night before front desk checked in the guest. On day 5 that guest paid ₱2,240 and checked out. Total retained guest cash was ₱16,850 over seven distinct receipts, which matched gross tender less change.

On day 1 one manager recorded ₱800 of synthetic bank-transfer evidence against the future booking. A second verified it against the synthetic statement. Day 7 retained the confirmed future booking, both nights, and that verified evidence, with no deposit journal for this active booking. The unpaid cancellation endpoint rejected the deposit-backed booking.

On day 4 reception marked a different guest as a no-show after the local arrival cutoff. An independent manager approved the ₱1,000 fee. Two managers reviewed ₱1,600 of synthetic bank evidence, posted the deposit liability once, allocated ₱1,000 to the fee, and documented an external ₱600 refund. The PMS response confirmed it sent no funds. Daily Closing reported an unresolved no-show before the review and a passing integrity check afterward. Four balanced journals left a net bank debit and a revenue credit of ₱1,000 each, with zero remaining deposit liability or receivable and no drawer movement.

The day 4 manager approved a ₱100 provisional goodwill credit on the future booking after front desk was denied. A separate ₱500 bank evidence entry was voided once by a different manager. The original ₱800 verified deposit evidence remained unchanged, and the provisional difference was ₱1,340. On day 6 a different manager approved a ₱15 reduction of the prior day's ₱50 supplies charge. The front desk recorded the ₱15 supplier return in the current drawer, an independent manager reviewed its evidence, and the clearing balance reached zero. The original expense and day 5 report remained intact.

After the seventh close, the historical reconciliation API returned each date's expected number of journals, debits, credits, counted cash and drawer variance. The report recognized ₱1,000 of no-show revenue on day 4 and ₱370 of expenses on day 5. Room revenue was zero under this fixture's posting configuration despite recorded cash receipts. Occupancy, ADR and RevPAR were unavailable because the fixture lacks independent room-night occupancy evidence. The next open date had no closed ledger or recognized room revenue.

The exact seven close dates and clock version 7 persisted within the fixture. Every duplicate close was rejected. Across seven drawers, expected cash was ₱20,315 and counted cash was ₱20,302, with the independently investigated net shortage of ₱13. The 13 posted journals balanced at ₱4,787 each in debits and credits. Supplier and employee liabilities remained ₱120 and ₱50. Guest deposit liability, receivables and expense correction clearing for the posted scenarios returned to zero. The future deposit remained verified evidence outside posted balances.

The separate loopback drill verified real payment interruption and process restart with a durable synthetic drawer. Joining that real process failure to the seven-day simulation remains open. The supported unpaid cancellation path rejects bookings with payment evidence. A successful cancellation of a paid stay requires an approved financial policy and workflow. [Payment interruption evidence](QA-DATABASE-CONCURRENCY.md)
