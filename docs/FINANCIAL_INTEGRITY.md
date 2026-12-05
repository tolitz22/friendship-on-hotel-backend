# Financial integrity

- Use integer minor units, currency, authoritative room-night rate/tax snapshots and explicit rounding. Keep deposits and refunds separate from recognized revenue.
- Preserve immutable posted payment/folio/correction history. Audited reversal or refund is not silent deletion. Keep payment custody and settlement semantics distinct.
- Routine authorized cash/bank record collection requires no extra manager review; manual evidence is not proof of external settlement. Maintain stronger approval/verification for sensitive corrections, refunds, voids and policy changes where applicable.
- Shift-free cash is supported with audit. Cashier shifts default disabled; when enabled, apply drawer opening/count/payout/reconciliation controls. Do not add tender/change requirements to disabled mode.
- Consolidated payments allocate to linked room balances atomically with idempotency, exact currency and immutable receipt evidence. Combined checkout must preflight all linked rooms and prevent partial settlement/departure.
- Complimentary room charges do not waive incidentals, deposits or other outstanding liabilities. Cancellation/no-show fees and losses use recorded booking policy outcomes.
- Recompute payable balances under lock before collection; reject stale/conflicting idempotency keys and over-allocation. Never treat staff attestation or sandbox webhook as bank verification.
- Supplier payments, employee reimbursement and cash payouts must reconcile to their actual source records; avoid double counting report revenue.
- Business-date close and financial reports must preserve historical snapshots and explain coverage, date basis and tax treatment. Do not restore obsolete UI approval steps.
- Verify both MySQL and PostgreSQL real-engine concurrent collection, refund, allocation and checkout tests. Validate fiscal compliance separately before public launch.

- Follow-up billing candidate adds explicit coverage of delegated reception bank-transfer collection, revocation, partial balances and exact receipt replay. This is existing consolidated endpoint behavior, not a new permission or evidence policy. Verification pending on isolated databases.
