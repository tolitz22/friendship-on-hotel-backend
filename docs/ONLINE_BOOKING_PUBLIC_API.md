# OB-5: catalog and quotation pilot

Public endpoints in routes/api/public-booking.php require BOOKING_PUBLIC_CATALOG_ENABLED=true, an explicit BOOKING_PUBLIC_CATALOG_HOTEL_IDS allowlist, an active hotel, publication-ready profile and activation intent. Default is off. Do not enable in production yet. There are no public hold, reservation or payment endpoints. Admin preview uses the same calculations without public exposure.

An admin explicitly selects one active website rate per visible room type. No other rate plans, internal rate names, rule IDs, inventory counts or storage paths are exposed. The API accepts one room per quote. Availability is advisory. Quotes require an approved tax policy for every night and a versioned rate-plan booking policy. Seasonal rates use the standard eligibility path (no corporate/promo code). Channel advance uses gross room charges; existing rate-plan deposit uses its existing entered-rate basis. The higher minimum applies for online payment. Security deposit is separate.

The encrypted quote token expires after ten minutes and binds hotel, dates, occupancy, rate, policy versions, room revision, pricing and tax review tokens. Staff preview tokens are never valid for public booking. OB-6/7 must decrypt, enforce expiry and purpose, recheck access, current mapping, room capacity, policies, tax charging readiness and inventory under the shared locks, and bind token consumption to a hold/idempotency key. The public quote is not a reservation, invoice, payment demand or stock hold. No tax writes or financial entries are created.

Pilot endpoints return data envelopes, with no-store and throttles. Photo responses are optimized data URLs using existing private storage. No credentials or private object keys are returned.
