# Production blockers

| ID | Gate | Evidence gap | Owner / required action | Release impact |
|---|---|---|---|---|
| QA-BLK-001 | Dual-engine database | Both isolated engines migrated and passed the full compatibility baseline, the opt-in row-lock check, and 29 CI race commands each. The expanded readiness probe also passed five forced lock interleavings. Sustained contention and local failure recovery remain open. | QA to complete the remaining local load and recovery scenarios | Blocks local GO |
| QA-BLK-002 | External acceptance | No authorization to push/deploy; Railway SHA, CI, storage, backup restore, monitoring, physical devices, employee UAT and professional reviews unverified | Owner must authorize deployment/access; hotel, accounting/privacy professionals must sign off | Blocks pilot/general GO, not independent local work |
| QA-BLK-003 | Dependency security | Resolved. Both audits passed after compatible updates. | QA to rerun for final candidate | Cleared for baseline |
| QA-BLK-004 | Browser acceptance | Mock matrix and local cookie-session smoke passed. Operational browser scenarios against the local API still need execution. | QA to extend the isolated synthetic fixture and run required workflows | Blocks local GO while mandatory scenarios remain open |

No production system or customer record has been accessed or changed.
