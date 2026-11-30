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
