# Financial integrity evidence

Run: `QA-20261130-01`.

The SQLite suite covers journal, folio settlement, night assessment, cashier, expense, liability, no-duplicate, and integrity-diagnostic cases. The committed PostgreSQL and MySQL seven-day fixtures were also reconciled independently after the application tests exited. Amounts below are in centavos.

| Check | Expected | Actual | Difference | Status |
|---|---:|---:|---:|---|
| Journal debits and credits, 13 journals | 478,700 each | 478,700 each | 0 | PASS |
| Cash receipts, eight distinct payments | 1,797,000 retained | 1,797,000 retained | 0 | PASS |
| Counted cash minus expected cash, seven reconciled drawers | −1,300 documented variance | −1,300 | 0 | PASS |
| Recovered installment, booking 5, shift 6, receipt 5, payment 8 | 1 receipt for 23,000 | 1 receipt for 23,000 | 0 | PASS |
| Supplier and employee ledger liabilities | 12,000 and 5,000 | 12,000 and 5,000 | 0 | PASS |

## Evidence recorded 2026-12-01

The targeted SQLite rerun covered 46 tests and 579 assertions, including the following independent expectations from `CashierShiftPhase52Test`. The API required an independent reviewer, preserved the original count, posted exactly one journal, and removed the shift blocker after disposition. Both tests rejected a duplicate approval.

| Scenario | Expected cash (centavos) | Actual count | Preserved variance | Posted journal |
|---|---:|---:|---:|---|
| ₱25 shortage | 50,000 | 47,500 | −2,500 | Debit shortage expense 2,500, credit cashier cash 2,500 |
| ₱12 overage | 50,000 | 51,200 | +1,200 | Debit cashier cash 1,200, credit overage income 1,200 |

On PostgreSQL database `foh_qa_browser`, property 1 was verified as `QA-20261130-01 Property A` before running the CLI. `finance:inspect-no-show-pilot 1` exited 1 with the expected disabled flags, missing open business date, and only one active administrator. `finance:inspect-no-show-journals 1` exited 0 with zero scanned journals. `pms:financial-integrity --hotel=1` exited 1 with `business_clock_not_open` and `no_show_carry_forward_not_checked`. The empty fixture exercises the diagnostics' handling of incomplete setup. It provides no evidence for transactional reconciliation.

After initialization via the real API, property 1 has business date `2026-12-01`. The service created confirmed booking 1 for December 5–7 using rate plan 1 at 112,000 centavos a night. Repeating the request with key `QA-20261130-01-PG-BOOKING-01` returned booking 1 with `idempotentReplay=true`. A direct PostgreSQL join of hotel, reservation, folio, and room-night entries independently returned two nights and 224,000 centavos. The folio API returned 224,000 centavos, a difference of zero. No payment was recorded.

A second `pms:financial-integrity --hotel=1` exited 0 with its implemented checks passed. It reported Daily Closing blocked pending cleared manager review. The fixture still needs journal-bearing transactions, configured actors, and independent seven-day reconciliation.

Through the same real API, an eligible admin opened and closed shift 1. No receipts or payouts were made. The independent expected count was the opening float of 50,000 centavos. The response and PostgreSQL agreed on 50,000 opening, expected, and counted centavos, zero variance, and `reconciled` status. Property A now also contains a second admin and one staff account per other supported role, created through the staff API.

The seven-day regression reconciled every day against separately calculated drawer counts and journal totals on SQLite, PostgreSQL and MySQL. The staged no-show journals balanced at 420,000 centavos of debits and credits, with zero remaining receivable and deposit liability. The regression also independently matched 12,000 centavos of supplier liabilities and 5,000 centavos of employee liabilities at the end of the week. This evidence comes from the carry-forward API test fixture. The durable browser hotel still needs a complete operational reconciliation. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

The historical report test checked the seven closed snapshots after rollover against these independent expectations. It matched each day's journal count and totals, drawer count and variance, the no-show revenue on December 4, and posted expenses on December 5. The room-revenue and occupancy metrics follow their separate accounting and observation evidence. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

The extended run verified 13 journals with 478,700 centavos each in debits and credits, seven reconciled drawers with 2,031,500 expected and 2,030,200 counted centavos, and seven receipts with 1,685,000 net centavos. A 1,500-centavo prior-day expense correction and later cash return cleared the related suspense account while preserving the original date's result. The future booking retained an 80,000-centavo verified deposit record and a provisional difference of 134,000 centavos after a discount and void. [Seven-day evidence](QA-SEVEN-DAY-SIMULATION.md)

## Persistent seven-day fixture and CLI

Independent queries after the test exited checked `financial_day_closes`, `financial_posting_journals`, `financial_posting_lines`, `cashier_shifts`, and `cashier_shift_receipts` joined to the original payment by hotel and payment ID. The exact seven dates persisted, with the clock on December 8 at version 7. December 4, 5, and 6 held 4, 6, and 3 journals. Their debits and credits were respectively 420,000, 54,500 and 4,200 each. The other dates held zero posted journal amounts under the fixture's configuration. The ledger totals and cash counts are independent of the API's closing and reconciliation responses.

`php artisan pms:financial-integrity --hotel=1 --format=json` exited 0 on both engines against `foh_qa_week_restart` with the simulation's financial switches. It scanned 13 journals, reported zero issues, and matched the supplier and employee subledgers to their ledger accounts. It reported the expected manager review requirement for December 8 and zero open cashier shifts. Physical cash counts and external bank confirmation require separate evidence. Live folio tax posting was disabled in this fixture.

## Folio-night tax, room revenue and corrected close

The eight `FolioNightAssessmentIntegrationTest` cases originally tried to build simplified tables over the migrated schema and stopped at duplicate-table errors on both native engines. They now use the migrations and transaction-scoped fixtures with real foreign keys. One MySQL retry briefly shared a schema with the first run while it was still migrating. The clean retry used a dedicated `foh_qa_tax_assessment` schema per engine.

The corrected suite passed eight tests and 68 assertions on SQLite. The four-file finance group passed 20 tests and 123 assertions with each native connection. The folio, disposition and integrity cases used the migrated engine. The separate tax-register comparison uses its own SQLite fixture even when invoked within the native group.

In the synthetic 11,200-centavo inclusive room-night example, approval posted 1,200 of VAT, and separate recognition posted 10,000 of room revenue once. An unchanged recognition replay returned the original journal. The test rejected an excessive recognition amount, a self-approval, and attempts to close with missing assessments, missing recognition or a pending correction. Independent approval of the synthetic benefit correction credited the folio 3,200, reversed VAT of 1,200 and reduced earned room revenue by 2,000. Direct ledger reads matched receivables of 8,000, room-revenue credit of 8,000, zero remaining VAT and deferred revenue, and 25,600 each in debits and credits across four balanced journals. The subsequent close persisted and advanced the clock by one date. This covers synthetic accounting behavior for the reviewed examples. Broader tax/report coverage and production finance acceptance remain open. [Defect register](QA-DEFECT-REGISTER.md)
