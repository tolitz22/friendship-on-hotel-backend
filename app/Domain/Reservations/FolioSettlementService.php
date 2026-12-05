<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 61: settlement evidence and allocation without replacing the folio.
 *
 * Verified means authorized review of documentary evidence or a reconciled
 * cashier shift; it does not mean PSP/bank API confirmation. No refund is
 * disbursed here. Booking charges/payments remain in their original tables.
 */
final class FolioSettlementService
{
    private function lockedFolio(Hotel $hotel, int $bookingId): object
    {
        if (!config('financial_accounting.enable_verified_settlement', false)) {
            throw ValidationException::withMessages([
                'activation' => 'Verified settlement writes require the staged finance activation setting.',
            ]);
        }
        app(ReadinessWriteGuard::class)->lockHotel($hotel);
        NoShowWorkflow::lockClockForNoShow($hotel, $bookingId);
        // Simplified checkout deliberately happens before shift review, but
        // post-departure financial mutations require a separate approved
        // correction flow, not an ordinary pre-checkout endpoint.
        if (config('financial_accounting.simplified_cashier_mode', false)
            && DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->where('lifecycle_state', 'checked_out')->exists()) {
            throw new HttpException(409,
                'The guest has checked out; use an owner-approved post-checkout finance correction workflow.');
        }
        return app(FolioAccountingService::class)->findFolio($hotel, $bookingId, true);
    }

    private function payment(Hotel $hotel, object $folio, int $paymentId): object
    {
        $row = DB::table('folio_payment_records')
            ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
            ->where('id', $paymentId)->lockForUpdate()->first();
        abort_unless($row !== null, 404);
        return $row;
    }

    public function prepareVerification(Hotel $hotel, int $bookingId, int $paymentId,
        int $actorId, string $kind, string $reference): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $paymentId, $actorId, $kind, $reference): array {
            $folio = $this->lockedFolio($hotel, $bookingId);
            $payment = $this->payment($hotel, $folio, $paymentId);
            $this->assertUnsigned($folio);
            if ($payment->status !== 'staff_confirmed') {
                throw ValidationException::withMessages(['payment' => 'Staff-confirmed payment evidence required.']);
            }
            if (!in_array($payment->method, ['cash', 'bank_transfer'], true)
                || !in_array($kind, ['bank_statement', 'cash_shift', 'cash_receipt'], true)
                || trim($reference) === '' || mb_strlen(trim($reference)) < 6
                || mb_strlen($reference) > 160
                || ($payment->method === 'cash' && !in_array($kind, ['cash_shift', 'cash_receipt'], true))
                || ($payment->method === 'bank_transfer' && $kind !== 'bank_statement')) {
                throw ValidationException::withMessages(['evidence' => 'Evidence type and reference must match the payment method.']);
            }
            if ($kind === 'cash_receipt') {
                $this->requireConsolidatedCashEvidence($hotel, $bookingId, $payment, trim($reference));
            }
            if ($kind === 'cash_shift' && !config('financial_accounting.cashier_shifts_enabled', false)) {
                throw ValidationException::withMessages(['evidence' => 'Cashier shift verification is disabled. Historical drawer evidence must be resolved through the original control.']);
            }
            if ($payment->method === 'bank_transfer'
                && DB::table('folio_settlement_verifications')
                    ->where('hotel_id', $hotel->id)
                    ->where('payment_record_id', '!=', $paymentId)
                    ->where('evidence_kind', 'bank_statement')
                    ->where('evidence_reference', trim($reference))
                    ->whereIn('status', ['pending', 'verified'])->exists()) {
                throw ValidationException::withMessages([
                    'evidence' => 'Bank evidence reference is already associated with another payment.',
                ]);
            }
            $existing = DB::table('folio_settlement_verifications')
                ->where('hotel_id', $hotel->id)->where('payment_record_id', $paymentId)->first();
            if ($existing !== null) {
                if ($existing->evidence_kind !== $kind || $existing->evidence_reference !== trim($reference)) {
                    throw ValidationException::withMessages(['payment' => 'This payment already has a different verification.']);
                }
                return $this->verification($existing);
            }
            $id = DB::table('folio_settlement_verifications')->insertGetId([
                'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                'payment_record_id' => $paymentId, 'evidence_kind' => $kind,
                'evidence_reference' => trim($reference), 'status' => 'pending',
                'prepared_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return $this->verification(DB::table('folio_settlement_verifications')->find($id));
        }, 3);
    }

    public function reviewVerification(Hotel $hotel, int $bookingId, int $verificationId,
        int $reviewerId, string $decision, string $note): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $verificationId, $reviewerId, $decision, $note): array {
            $folio = $this->lockedFolio($hotel, $bookingId);
            $this->assertUnsigned($folio);
            $verification = DB::table('folio_settlement_verifications')
                ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                ->where('id', $verificationId)->lockForUpdate()->first();
            abort_unless($verification !== null, 404);
            if ($verification->status !== 'pending') {
                throw ValidationException::withMessages(['verification' => 'Only pending evidence can be reviewed.']);
            }
            if (!in_array($decision, ['verify', 'reject'], true) || mb_strlen(trim($note)) < 10) {
                throw ValidationException::withMessages(['decision' => 'A decision and substantive review note are required.']);
            }
            $payment = $this->payment($hotel, $folio, (int) $verification->payment_record_id);
            if ($payment->status !== 'staff_confirmed') {
                throw ValidationException::withMessages(['payment' => 'Payment is no longer staff confirmed.']);
            }
            $independent = $payment->method !== 'bank_transfer'
                || PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId);
            if ($decision === 'verify' && $independent && (int) $verification->prepared_by === $reviewerId) {
                throw ValidationException::withMessages(['reviewer' => 'A different administrator must verify payment evidence.']);
            }
            if ($decision === 'verify' && $independent && (int) $payment->recorded_by === $reviewerId) {
                throw ValidationException::withMessages([
                    'reviewer' => 'The payment recorder cannot independently verify their own evidence.',
                ]);
            }
            if ($decision === 'verify' && $payment->method === 'cash' && $verification->evidence_kind === 'cash_receipt') {
                $this->requireConsolidatedCashEvidence($hotel, $bookingId, $payment, $verification->evidence_reference);
            } elseif ($decision === 'verify' && $payment->method === 'cash') {
                $receipt = DB::table('cashier_shift_receipts as sr')
                    ->join('cashier_shifts as cs', 'cs.id', '=', 'sr.shift_id')
                    ->where('sr.hotel_id', $hotel->id)->where('cs.hotel_id', $hotel->id)
                    ->where('sr.payment_id', $payment->id)->where('cs.status', 'reconciled')
                    ->where('sr.amount_minor', $payment->amount_minor)->first(['cs.id']);
                if ($receipt === null) {
                    throw ValidationException::withMessages(['payment' => 'Cash shift must be reconciled before verification.']);
                }
                if ($verification->evidence_reference !== 'shift-'.$receipt->id) {
                    throw ValidationException::withMessages(['evidence' => 'Cash evidence must match the reconciled shift reference.']);
                }
            }
            DB::table('folio_settlement_verifications')
                ->where('id', $verificationId)->where('hotel_id', $hotel->id)->update([
                    'status' => $decision === 'verify' ? 'verified' : 'rejected',
                    'reviewed_by' => $reviewerId, 'review_note' => trim($note),
                    'reviewed_at' => now(), 'updated_at' => now(),
                ]);
            return $this->verification(DB::table('folio_settlement_verifications')->find($verificationId));
        }, 3);
    }

    public function allocate(Hotel $hotel, int $bookingId, int $paymentId, int $actorId,
        string $key, string $payerKind, string $payerReference, int $amountMinor, ?int $entryId): array
    {
        return DB::transaction(function () use (
            $hotel, $bookingId, $paymentId, $actorId, $key, $payerKind, $payerReference, $amountMinor, $entryId
        ): array {
            $folio = $this->lockedFolio($hotel, $bookingId);
            $this->assertUnsigned($folio);
            $isNoShow = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->where('lifecycle_state', 'no_show')->exists();
            $postJournal = $isNoShow && config('financial_accounting.enable_no_show_allocation_posting', false);
            if ($amountMinor < 1 || $amountMinor > 100000000000
                || !in_array($payerKind, ['guest', 'company', 'group'], true)
                || mb_strlen(trim($payerReference)) < 3 || mb_strlen($payerReference) > 120
                || mb_strlen($key) < 8 || mb_strlen($key) > 100) {
                throw ValidationException::withMessages(['allocation' => 'Invalid allocation payer, amount or request key.']);
            }
            $existing = DB::table('folio_settlement_allocations')->where('hotel_id', $hotel->id)
                ->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ((int) $existing->folio_id !== (int) $folio->id
                    || (int) $existing->payment_record_id !== $paymentId
                    || $existing->payer_kind !== $payerKind
                    || $existing->payer_reference !== trim($payerReference)
                    || (int) $existing->amount_minor !== $amountMinor
                    || (int) ($existing->folio_entry_id ?? 0) !== ($entryId ?? 0)) {
                    throw ValidationException::withMessages(['requestKey' => 'Allocation key already used for different details.']);
                }
                if ($postJournal) {
                    // Replay must not silently backfill an allocation made before activation.
                    $journal = DB::table('financial_posting_journals')->where('hotel_id', $hotel->id)
                        ->where('idempotency_key', 'no-show-allocation-'.$existing->id)->first();
                    if ($journal === null) {
                        throw ValidationException::withMessages(['allocation' => 'Existing allocation requires separate journal reconciliation.']);
                    }
                    $journalId = app(\App\Services\Finance\NoShowAllocationJournalService::class)
                        ->post($hotel, $bookingId, (int) $folio->id, (int) $existing->id, $actorId);
                    return ['id' => (string) $existing->id, 'replayed' => true, 'journalId' => (string) $journalId];
                }
                return ['id' => (string) $existing->id, 'replayed' => true];
            }
            // A group payer allocation changes settlement only, never gross
            // room charges or VAT. Validate existing evidence before allocating.
            app(\App\Services\Finance\TaxAwareDispositionGuard::class)->assertIntact($folio);
            $payment = $this->payment($hotel, $folio, $paymentId);
            abort_if($payment->method === 'paymongo', 409, 'Gateway deposit allocation requires the dedicated receivables journal workflow.');
            $verified = DB::table('folio_settlement_verifications')
                ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                ->where('payment_record_id', $paymentId)->where('status', 'verified')->exists();
            if ($payment->status !== 'staff_confirmed' || !$verified) {
                throw ValidationException::withMessages(['payment' => 'Verified payment evidence required for allocation.']);
            }
            $allocated = (int) DB::table('folio_settlement_allocations')
                ->where('hotel_id', $hotel->id)->where('payment_record_id', $paymentId)->sum('amount_minor');
            $reservedRefunds = (int) DB::table('folio_refund_requests')
                ->where('hotel_id', $hotel->id)->where('payment_record_id', $paymentId)
                ->whereIn('status', ['requested', 'approved'])->sum('amount_minor');
            $net = app(FolioAccountingService::class)->summaryFor($folio)['netRecordedChargesMinor'];
            if ($isNoShow) {
                if ($entryId !== null) {
                    throw ValidationException::withMessages(['folioEntryId' => 'No-show fees require a folio-level allocation, not an unused room night.']);
                }
                $clearance = app(NoShowRefundEligibility::class)->review($hotel, $bookingId);
                if (!NoShowWorkflow::enabled((int) $hotel->id) || !$clearance['financialClearanceValid']) {
                    throw ValidationException::withMessages(['allocation' => 'Complete no-show financial clearance before allocating payments.']);
                }
            }
            $folioAllocated = (int) DB::table('folio_settlement_allocations')
                ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                ->sum('amount_minor');
            if ($net < 0 || $folioAllocated > $net || $amountMinor > $net - $folioAllocated) {
                throw ValidationException::withMessages([
                    'amountMinor' => 'Allocations cannot exceed the folio net charges after credits and discounts.',
                ]);
            }
            if ($allocated > (int) $payment->amount_minor
                || $reservedRefunds > (int) $payment->amount_minor - $allocated
                || $amountMinor > (int) $payment->amount_minor - $allocated - $reservedRefunds) {
                throw ValidationException::withMessages(['amountMinor' => 'Payment allocation exceeds verified payment amount.']);
            }
            if ($entryId !== null) {
                $entry = ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $hotel->id)
                    ->where('folio_id', $folio->id)->where('id', $entryId)->first();
                abort_unless($entry !== null, 404);
                $entryAllocated = (int) DB::table('folio_settlement_allocations')
                    ->where('hotel_id', $hotel->id)->where('folio_entry_id', $entryId)->sum('amount_minor');
                if ($entryAllocated > (int) $entry->amount_minor
                    || $amountMinor > (int) $entry->amount_minor - $entryAllocated) {
                    throw ValidationException::withMessages(['folioEntryId' => 'Allocation exceeds the original room-night charge.']);
                }
            }
            $id = DB::table('folio_settlement_allocations')->insertGetId([
                'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                'payment_record_id' => $paymentId, 'folio_entry_id' => $entryId,
                'payer_kind' => $payerKind, 'payer_reference' => trim($payerReference),
                'amount_minor' => $amountMinor, 'idempotency_key' => $key,
                'allocated_by' => $actorId, 'created_at' => now(),
            ]);
            if ($postJournal) {
                $journalId = app(\App\Services\Finance\NoShowAllocationJournalService::class)
                    ->post($hotel, $bookingId, (int) $folio->id, (int) $id, $actorId);
                return ['id' => (string) $id, 'replayed' => false, 'journalId' => (string) $journalId];
            }
            return ['id' => (string) $id, 'replayed' => false];
        }, 3);
    }

    public function signoff(Hotel $hotel, int $bookingId, int $actorId): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $actorId): array {
            $folio = $this->lockedFolio($hotel, $bookingId);
            $existing = DB::table('folio_settlement_signoffs')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->first();
            if ($existing !== null) {
                return ['id' => (string) $existing->id, 'replayed' => true];
            }
            $statement = $this->statement($hotel, $bookingId);
            $stayCanClose = $statement['status'] === 'checked_out'
                || ($statement['status'] === 'checked_in'
                    && now($hotel->timezone ?: 'Asia/Manila')->toDateString() >= $statement['checkOut']);
            if (!$stayCanClose) {
                throw ValidationException::withMessages([
                    'booking' => 'Sign the folio after checkout or once the in-house guest reaches their scheduled departure date.',
                ]);
            }
            if (!$statement['canSignOff']) {
                throw ValidationException::withMessages(['settlement' => implode(' ', $statement['blockers'])]);
            }
            // Cashier shift state, staff display names, and review handoff are
            // mutable operational metadata. Keep them in the API response,
            // but never embed them in the immutable financial sign-off snapshot.
            $snapshot = $statement;
            unset($snapshot['cashShiftContexts'], $snapshot['simplifiedCashierModeEnabled'],
                $snapshot['routineCashCheckoutEligible'], $snapshot['routineCashCheckoutReason'],
                $snapshot['routineCashCheckoutAudit'], $snapshot['requiresIndependentPaymentReview'],
                $snapshot['consolidatedOperationalCheckout']);
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
            $id = DB::table('folio_settlement_signoffs')->insertGetId([
                'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                'reservation_record_id' => $bookingId, 'approved_by' => $actorId,
                'net_charges_minor' => $statement['netRecordedChargesMinor'],
                'verified_allocated_minor' => $statement['verifiedAllocatedMinor'],
                'snapshot_sha256' => hash('sha256', $encoded),
                'statement_snapshot' => $encoded, 'signed_at' => now(),
            ]);
            return ['id' => (string) $id, 'replayed' => false];
        }, 3);
    }

    public function statement(Hotel $hotel, int $bookingId): array
    {
        return app(FolioSettlementStatementReader::class)->statement($hotel, $bookingId);
    }

    /** Independently review a recorded cash receipt, never claim a drawer count or bank deposit. */
    private function requireConsolidatedCashEvidence(Hotel $hotel, int $bookingId, object $payment, string $reference): void
    {
        $evidence = app(ConsolidatedCheckoutPolicy::class)->shiftlessEvidence($hotel, $bookingId, [
            'id' => (string) $payment->id, 'amountMinor' => (int) $payment->amount_minor,
            'method' => $payment->method, 'status' => $payment->status, 'verificationStatus' => null,
        ]);
        if ($evidence === null || $reference !== 'receipt-'.$evidence['consolidatedReceiptId']) {
            throw ValidationException::withMessages(['evidence' => 'Use the actual recorded consolidated cash receipt reference.']);
        }
    }

    private function assertUnsigned(object $folio): void
    {
        if (DB::table('folio_settlement_signoffs')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->exists()) {
            throw ValidationException::withMessages(['settlement' => 'Signed folio is immutable; use a post-checkout adjustment workflow.']);
        }
    }

    private function verification(object $row): array
    {
        return [
            'id' => (string) $row->id, 'paymentId' => (string) $row->payment_record_id,
            'status' => $row->status, 'evidenceKind' => $row->evidence_kind,
            'evidenceReference' => $row->evidence_reference,
            'preparedBy' => (string) $row->prepared_by,
            'reviewedBy' => $row->reviewed_by === null ? null : (string) $row->reviewed_by,
        ];
    }
}
