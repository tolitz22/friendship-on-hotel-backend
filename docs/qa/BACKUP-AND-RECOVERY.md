# Backup and recovery

Status: external configuration and restore drill BLOCKED pending authorized Railway access.

Acceptance requires automated database and attachment backups, documented encryption/access/retention, restoration into a separately named isolated destination, application compatibility verification, and reconciliation of bookings, staff, folios, journals, deposits, liabilities and attachments. A configured backup is not a pass without restore evidence.

Proposed business targets from the master specification are RPO no more than one hour and RTO no more than four hours; these remain unapproved and unmeasured.

## Local PostgreSQL restore drill

On 2026-12-01, run `QA-20261130-01` took a custom-format `pg_dump` of the isolated synthetic `foh_qa_browser` database and restored it using `pg_restore --exit-on-error --single-transaction` into the newly created `foh_qa_browser_restore_20261201` database on the local PostgreSQL 16 container. The source remained available.

Source and restore both contained 2 hotels, 6 staff memberships, 1 reservation, 1 reconciled cashier shift, 224,000 centavos in folio entries and 114 migration records. Laravel connected to the restored database and `pms:financial-integrity --hotel=1` exited 0. It preserved the open 2026-12-01 business date and its outstanding manager-review blocker. The local dump contains synthetic fixture data and stays inside the QA container.

## Attachment restore retest

Later in the same run, the team repeated the custom-format dump and single-transaction restore into the newly named `foh_qa_browser_restore_20261201_attachments` database. Dump took 0.76 seconds, restore took 4.72 seconds, and the local archive was 564,965 bytes. Source and destination matched on two hotels, 19 hotel memberships, one reservation, two folio lines, two cashier shifts, and six private attachments. PostgreSQL decoded each restored attachment and independently computed the same six SHA-256 hashes as the source and stored integrity fields.

Laravel's HTTP kernel connected to the restored database using the current code. A synthetic receptionist downloaded attachment 5 from conversation 9 with HTTP 200 and the matching SHA-256. An administrator from the other property received HTTP 404. The temporary access tokens were removed. `pms:financial-integrity --hotel=1` exited 0 and confirmed that the open date still required manager night-audit review before closing.

These timings cover small synthetic dumps and restore commands. Deployed scheduling, encrypted off-host retention, a journal-bearing restore, and end-to-end recovery objectives under representative conditions remain open.
