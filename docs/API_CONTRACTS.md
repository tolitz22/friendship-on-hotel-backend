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

## Room type metadata and pricing

Room type create/edit accepts `roomKind` (`private` or `shared`, descriptive only), `baseOccupancy` (adults, 1 through `maxOccupancy`), and optional `baseNightlyMinor` (integer minor units). Legacy rows without base occupancy use maximum occupancy. Maximum occupancy remains the booking capacity limit. Initial price creation uses the existing standard rate plan; editing an existing rate requires its ID and expected price. Bathroom type, category and occupancy-based pricing are intentionally excluded. The additive migration does not change existing bookings.

### Booking history linked rooms

`GET /api/v1/hotels/{hotel}/bookings/{booking}/history` retains `reservation.read` and existing pagination. `meta.reservationId` is the requested booking, `meta.groupId` is nullable, and `meta.memberBookingIds` contains the authorized hotel's current linked booking IDs (the requested ID alone for an unlinked booking). Every event `reservationId` belongs to this set. Optional `bookingReference`, `currentRoomNumber`, and `roomTypeName` identify the event's associated booking using current room metadata, not an event-time room snapshot. The feed lists persisted booking events only; separately recorded finance and special requests remain in their authorized workflows.
