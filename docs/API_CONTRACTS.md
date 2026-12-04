# API contract maintenance

Source of truth for implemented routes: routes/api.php and routes/api/ domain files; for payloads: controllers, validation/resources, tests and frontend TypeScript adapters.

- API prefix /api/v1; staff hotel routes /hotels/{hotel}/..., separate platform and /public boundaries.
- Auth routes include /auth/spa-login and /auth/login, and authenticated /auth/me. Keep cookie and bearer compatibility and appropriate CSRF/token rules.
- Maintain hotel and nested-resource scope, effective permissions and documented throttling. A permission middleware may coexist with an inherited administrator boundary; verify both.
- Return stable JSON keys, ID types, enum values, nullability and pagination. Do not change types or introduce mock success on error.
- Use existing HTTP status conventions; distinguish invalid input, authentication, authorization, missing/scoped resources and conflicts.
- Booking operations include /bookings, /bookings/{booking}/additional-rooms, /cancel-direct, /check-in, /check-out and /assign-room; consult current route definitions for methods and exact permissions.
- Consolidated billing includes /bookings/{booking}/consolidated-bill, /consolidated-payment-preview and /consolidated-payments. Previews are not settlement; post operations revalidate locked balances.
- Public endpoints must not expose staff DTOs, guest records or internal inventory details beyond the intended contract.
- Test API changes against actual frontend callers, update both contracts when necessary, and document migration/compatibility implications.
