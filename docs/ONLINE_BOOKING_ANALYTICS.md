# OB-11.2 — Website analytics integration

This is optional, consent-based measurement for the future public booking website. It never creates or changes a reservation, hold, payment, inventory, or financial record.

## Pilot configuration

- `BOOKING_PUBLIC_ANALYTICS_ENABLED=false` (default).
- `BOOKING_PUBLIC_ANALYTICS_HOTEL_IDS=` (comma-separated hotel IDs, explicit allowlist).
- Existing public catalog gates still apply. Run migrations before enabling. Enable only for approved properties after acceptance; not required for booking.

## Website client contract

All calls are JSON POST under `/api/v1/public/hotels/{slug}/analytics`. Use a cryptographically random 32-byte token encoded as 64 lowercase hex characters, scoped to the property and browser session. Start only after analytics consent. Do not reuse after 24 hours; rotate it and clear local storage on withdrawal. Use the same token for retries. Do not transmit guest details, URLs, referrers, IP addresses, user agents, booking references, or arbitrary UTM text. Only pass approved non-personal campaign codes (letters, digits, underscore, hyphen); omit unrecognized values. The analytics tables store token hashes, not the tokens or checkout secrets.

| Path | JSON body |
|---|---|
| /session | sessionToken, consent: true, optional source, medium, campaign |
| /event | sessionToken, event: availability_search or room_selection |
| /checkout | sessionToken, holdId, checkoutSecret (from a successful real hold) |
| /forget | sessionToken (withdrawal; delete session and analytics-only links) |

Emit search/selection after the corresponding UI action; do not emit these from staff preview. Call /checkout immediately after a real hold succeeds, including idempotent retries. Never make analytics failure block the guest booking flow. A 410 requires rotating the session token; a 404 may indicate disabled tracking. Do not log tokens or secrets. Avoid automatic retry loops on 4xx.

Client events are advisory (public clients can forge them); confirmed and submitted outcomes are derived only from tenant-scoped hold and request records. One hold may belong to one session only. Multiple holds in one session still count as one session per stage. Sessions are not unique people; nonconsenting, blocked, or failed tracking is excluded. Marketing attribution is first touch, not ad-platform verified. Stage counts are independent observed milestones, not a strictly ordered sequence. Abandonment is a linked-checkout session at least 24 hours old with no confirmed booking and no live hold. It is not a financial cancellation. Later confirmation may change prior cohorts. No data before instrumentation is reconstructed.

## Staff report

GET /api/v1/hotels/{hotel}/reports/website-conversion?from=YYYY-MM-DD&to=YYYY-MM-DD

Administrator only; inclusive hotel-local session creation dates, current outcomes; maximum 366 days. Campaign breakdown includes top 20 by sessions. Missing denominators return null. Sessions retained for 400 days; daily scheduled pruning removes only analytics rows and links. A range intersecting retention cutoff may be incomplete.

Deploy backend migration before frontend. The website itself is not part of this PMS repository; integrate the above calls in the separate website when available.
