# Security and data protection

Report vulnerabilities privately to the repository owner through an approved private channel; do not open public issues containing exploitable details or personal data.

## Required safeguards
- Verify active users, hotel membership and effective permissions for every protected action. Never rely on a client-selected role or hotel alone.
- Protect initial hotel owner membership; platform administration is separate. No automatic privilege escalation, credential sharing or public staff registration.
- Use trusted Sanctum stateful origins, CSRF protection, HTTPS, secure cookie settings and rate limits. Preserve token abilities for bearer clients.
- Impersonation must be explicit, restricted and audited with real/effective actor.
- Keep secrets in environment/secret storage, not source, logs, screenshots or responses. Restrict storage uploads by type, size and tenant; authorize private downloads.
- Minimize guest data and never expose raw SQL, bindings, tokens, session IDs, payment credentials or stack traces.
- Verify external signatures, tenant/merchant bindings and idempotency before trusted financial posting.
- Do not run destructive operations or tests on deployed databases. Follow [testing](docs/TESTING.md) and [deployment](docs/DEPLOYMENT.md).
- Test cross-hotel access, unauthorized actions, permission revocation and owner protection; review dependency advisories. Do not claim compliance or security certification without evidence.
