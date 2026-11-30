# Production runbook

Draft status: NOT VERIFIED. No deployment is authorized by this document.

Before deployment: record approved frontend/backend SHAs, green local gates and remote CI; verify environment/cookie/CORS/debug/queue/scheduler/storage settings; take and restore-test a backup in isolation; define maintenance window and migration forward/rollback compatibility.

During deployment: announce change window, deploy the approved immutable revisions, run only reviewed forward migrations, verify health and authenticated role smoke tests, then monitor errors, latency, failed jobs and financial integrity.

Rollback trigger: authentication/tenant exposure, lost or duplicate financial writes, double booking, inability to check in/out or close, migration failure, or sustained service failure. Stop writes where safe, preserve logs/evidence, restore the prior compatible application revision, and use the separately tested recovery procedure. Never improvise destructive database rollback.
