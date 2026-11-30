# Go-live decision

Current decision: **LOCAL NO-GO**.

Dependency audits, the SQLite and MySQL baselines, the mock browser matrix, real loopback cookie and cashier checks, both clean migrations, and the repository's 28 race scenarios per engine have passed. The PostgreSQL compatibility baseline is still running. The seven-day test passed on all three engines for the paid stay, cashier and payables subset. Additional operation races, real browser workflows, the full seven-day scenario, and performance gates remain open. Production and pilot acceptance also require external verification and authorization. See [QA progress](QA-PROGRESS.md) for evidence.
