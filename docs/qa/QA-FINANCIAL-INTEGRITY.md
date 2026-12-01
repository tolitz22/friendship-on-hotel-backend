# Financial integrity evidence

Run: `QA-20261130-01`.

The SQLite suite has shown passing journal, folio settlement, night assessment, cashier, expense, liability, no-duplicate, and integrity-diagnostic cases. This is preliminary automated evidence, not the independent persistent-database reconciliation required for release.

| Check | Expected | Actual | Difference | Status |
|---|---:|---:|---:|---|
| Persistent synthetic hotel journal debits vs credits | 0 | Not run | Unknown | NOT STARTED |
| Guest folio/receivable control | 0 | Not run | Unknown | NOT STARTED |
| Cash drawer/receipt control | 0 | Not run | Unknown | NOT STARTED |
| Deposits/liabilities control | 0 | Not run | Unknown | NOT STARTED |

## Evidence recorded 2026-12-01

The targeted SQLite rerun covered 46 tests and 579 assertions, including the following independent expectations from `CashierShiftPhase52Test`. The API required an independent reviewer, preserved the original count, posted exactly one journal, and removed the shift blocker after disposition. Both tests rejected a duplicate approval.

| Scenario | Expected cash (centavos) | Actual count | Preserved variance | Posted journal |
|---|---:|---:|---:|---|
| ₱25 shortage | 50,000 | 47,500 | −2,500 | Debit shortage expense 2,500, credit cashier cash 2,500 |
| ₱12 overage | 50,000 | 51,200 | +1,200 | Debit cashier cash 1,200, credit overage income 1,200 |

On PostgreSQL database `foh_qa_browser`, property 1 was verified as `QA-20261130-01 Property A` before running the CLI. `finance:inspect-no-show-pilot 1` exited 1 with the expected disabled flags, missing open business date, and only one active administrator. `finance:inspect-no-show-journals 1` exited 0 with zero scanned journals. `pms:financial-integrity --hotel=1` exited 1 with `business_clock_not_open` and `no_show_carry_forward_not_checked`. The empty fixture exercises the diagnostics' handling of incomplete setup. It provides no evidence for transactional reconciliation.

Continue with a configured fixture and compare independently computed amounts with persisted journal and source records after operational transactions and daily closes.

After initialization via the real API, property 1 has business date `2026-12-01`. The service created confirmed booking 1 for December 5–7 using rate plan 1 at 112,000 centavos a night. Repeating the request with key `QA-20261130-01-PG-BOOKING-01` returned booking 1 with `idempotentReplay=true`. A direct PostgreSQL join of hotel, reservation, folio, and room-night entries independently returned two nights and 224,000 centavos. The folio API returned 224,000 centavos, a difference of zero. No payment was recorded.

A second `pms:financial-integrity --hotel=1` exited 0 with its implemented checks passed. It reported Daily Closing blocked pending cleared manager review. The fixture still needs journal-bearing transactions, configured actors, and independent seven-day reconciliation.

Through the same real API, an eligible admin opened and closed shift 1. No receipts or payouts were made. The independent expected count was the opening float of 50,000 centavos. The response and PostgreSQL agreed on 50,000 opening, expected, and counted centavos, zero variance, and `reconciled` status. Property A now also contains a second admin and one staff account per other supported role, created through the staff API.

The seven-day regression reconciled every day against separately calculated drawer counts and journal totals on SQLite, PostgreSQL and MySQL. The staged no-show journals balanced at 420,000 centavos of debits and credits, with zero remaining receivable and deposit liability. The regression also independently matched 12,000 centavos of supplier liabilities and 5,000 centavos of employee liabilities at the end of the week. This evidence comes from the carry-forward API test fixture. The durable browser hotel still needs a complete operational reconciliation. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

The historical report test checked the seven closed snapshots after rollover against these independent expectations. It matched each day's journal count and totals, drawer count and variance, the no-show revenue on December 4, and posted expenses on December 5. The room-revenue and occupancy metrics follow their separate accounting and observation evidence. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

The extended run verified 13 journals with 478,700 centavos each in debits and credits, seven reconciled drawers with 2,031,500 expected and 2,030,200 counted centavos, and seven receipts with 1,685,000 net centavos. A 1,500-centavo prior-day expense correction and later cash return cleared the related suspense account while preserving the original date's result. The future booking retained an 80,000-centavo verified deposit record and a provisional difference of 134,000 centavos after a discount and void. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)
