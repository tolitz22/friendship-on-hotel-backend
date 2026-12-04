# Current PMS business rules

These are intended operational rules as of 2026-12-05, not certification that every workflow passes. Verify current services, permissions and tests before modifying a domain. Historical phase notes are not policy authority.

## Bookings and availability
- Sell room-type capacity with optional deferred physical assignment; enforce no overbooking and no overlapping assigned stays using transactional availability. Date intervals are checkout-exclusive and hotel-local.
- Use Bookings and Calendar as user-facing labels. One booking may include multiple rooms; expose one coherent booking status and consolidated account. Separate group booking/billing screens are hidden for now; do not remove existing backend contracts simply because UI is hidden.
- Advance payment is optional at creation where policy permits. Security deposit timing and amounts follow configured hotel policy.
- Authorized staff may create, assign, amend, transfer, extend, check in/out, cancel and mark no-show subject to current lifecycle, capacity, readiness and financial guards. Early check-in/out is supported subject to those guards. Routine cancellation does not require manager approval.
- Complimentary bookings and authorized complimentary extensions are supported; unrelated incidental charges and unresolved deposits still require settlement.
- Past rate-calendar dates are not editable. Hotel-local date is authoritative.

## Housekeeping and room readiness
- Keep housekeeping and inspection in a simple operational task workflow; routine manager approval is not required. Allow authorized housekeeping users to work according to current hotel permissions and assignment rules. Start cleaning before checklist updates.
- Checkout creates turnover once. Cleanliness, occupancy, physical assignment, maintenance blocks and room availability remain distinct. Preserve transactional readiness checks where applicable; do not assume every historical opt-in setting is active.
- Keycard/CCTV integrations remain deferred. Mock authorizations never operate physical hardware.

## Payments and reports
- Routine authorized payment collection does not require independent manager review. Preserve evidence, audit and separate external verification semantics. Void, refund and significant discount follow applicable authorization and approval rules; do not invent thresholds.
- Cashier shifts default off; shift-free cash remains auditable. When enabled, drawer custody, payout, counting and reconciliation use existing policies. Admin/manager close should not require redundant approval; verify implementation.
- Consolidated collection and shift-free consolidated cash are always available without enablement flags. Checkout cannot bypass applicable unresolved charges/deposits. Never double-post.
- Record expenses, reimbursements and supplier payments according to their distinct accounting flows. Cancellation/no-show fees and losses depend on actual configured policy outcomes.
- Retain business-date controls, financial snapshots and daily close integrity; do not reintroduce mandatory night audit as a routine UI step. Report occupancy, ADR, RevPAR, revenue and balance using authoritative data, definitions and date basis.
- Tax rates, effective dates, receipts and fiscal treatment must be validated against approved policy and applicable law before live financial use.

## Access and property administration
- New hotel creation atomically establishes a protected initial owner membership, separate from platform admin. Ordinary staff operations cannot deactivate, demote or strip owner access.
- Staff roles are hotel-specific and permission-based. Protected owner/platform capabilities and permission dependencies are enforced on server. See PERMISSIONS.md.
- Public online booking is a separate API boundary; do not enable live provider collection or claim public go-live until end-to-end checks and operational approval are complete.

## Change control
If behavior, configuration, tests and these intended rules disagree, record the discrepancy, resolve with evidence and update affected documentation. Do not silently choose a new financial, permission or inventory policy. See [go-live checklist](GO_LIVE_CHECKLIST.md).
