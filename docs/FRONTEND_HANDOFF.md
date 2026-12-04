# Current frontend handoff

Frontend: https://github.com/tolitz22/friendship-on-hotel-frontend (separate repository, main branch). React, Vite, TypeScript, Tailwind, TanStack Router/Query/Table.

- Intended live configuration: VITE_DATA_SOURCE=api, VITE_AUTH_MODE=cookie. Verify deployment configuration separately; do not infer actual Railway values from this document.
- Backend API v1 is authoritative. The browser uses Sanctum stateful sessions/CSRF with trusted origins; bearer clients remain compatible. Do not silently fall back to mock data after API errors.
- Staff requests use selected hotel context and server-enforced permissions. Platform and guest-facing booking routes are separate.
- Current UI direction: Bookings, Calendar (formerly Room Rack), Rooms & Readiness, Housekeeping, Accounts/Transactions, reports and settings. One booking detail flow supports additional rooms, consolidated payment and checkout.
- Keep routine payment/cancellation flows simple; do not reintroduce manager confirmation, shift drawer UI when disabled, mandatory night audit or separate group booking UI.
- Preserve API ID types, nullable fields, camelCase DTO keys, status semantics, permission flags and validation errors. Verify both repositories when making contract changes; do not edit frontend as a side effect of unrelated backend work.
- Invalidate affected hotel-scoped client queries after mutations. On authorization or network failure, display truthful errors and do not present stale/mock financial or availability data as current.
- Browser regression and role-based acceptance must use authorized synthetic Client Demo data only. Test multiple rooms, checkout balances, deposits, permission revocation, and hotel switching. Public booking go-live is a separate approval gate.

See [API contracts](API_CONTRACTS.md) and [business rules](BUSINESS_RULES.md). Prior phase handoff notes are historical, not instructions to return to mock mode.
