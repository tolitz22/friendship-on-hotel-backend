# OB-11.5 — Availability & pricing calendar

GET /api/v1/public/hotels/{slug}/availability-calendar
GET /api/v1/hotels/{hotel}/online-booking-preview/availability-calendar (administrator preview)

Query: from, to (inclusive arrival dates, maximum 31), roomTypeId (required, published room type), nights (1–31), adults, children, optional websitePromoCode. Example: ?from=2026-12-01&to=2026-12-31&roomTypeId=12&nights=2&adults=2&children=0

Each day is a candidate arrival date for the SAME selected length and occupancy. Departure is date + nights. Availability means stock, website restrictions, approved tax/rate policies and an advisory price are present; payment/gateway activation is separate. A past date, lead-window restriction, stop sell on any occupied night, closed arrival/departure, min/max stay or cutoff yields unavailable. Missing approved pricing yields price_unavailable. No price is returned for unavailable dates.

Money is integer minor units, tax-inclusive. firstNightMinor is the first night of the selected stay, not the nightly average. stayTotalMinor includes all room nights and applicable room tax, not security deposit or other fees. Optional code previews the existing eligible promotion; if it cannot apply, regular pricing can still be available, so check promotionApplied and promotionalStayTotalMinor. Never advertise a promo price as guaranteed. No automatic code selection. Only one room type per request to bound workload; use the published room list to choose the room type. Calendar is not a rate quote or a checkout hold.

Preloads inventory, rules, rate plan, tax policies, and optional promotion across the requested arrival range plus departure lookahead. Uses same existing seasonal rate calculation and website restriction predicate, no per-day quote token generation, no write/lock. No public internal inventory counts, staff reserve, rate plan ID, tax policy ID, promotion quota, or hotel ID. No-store, existing public catalog gates and additional calendar throttle. Maximum request span 31 candidate arrivals and 31 nights; dates within hotel-local today minus 31 to plus 730. Always POST /quotes before checkout; hold creation revalidates inventory and prices. Staff preview uses same logic but does not require public activation. No new database migration or environment flag.
