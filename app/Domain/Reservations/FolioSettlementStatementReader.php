<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read the authoritative guest statement and its checkout readiness. */
final class FolioSettlementStatementReader
{
    public function statement(Hotel $hotel, int $bookingId): array
    {
        $folio = app(FolioAccountingService::class)->findFolio($hotel, $bookingId);
        $booking = DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->where('id', $bookingId)->first();
        abort_unless($booking !== null, 404);

        $summary = app(FolioAccountingService::class)->summaryFor($folio);
        $charges = ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $hotel->id)
            ->where('folio_id', $folio->id)->orderBy('id')
            ->get(['id', 'entry_type', 'description', 'stay_date', 'amount_minor'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'type' => $r->entry_type,
                'description' => $r->description, 'stayDate' => $r->stay_date,
                'amountMinor' => (int) $r->amount_minor,
            ])->all();
        $taxAllocations = [];
        if (Schema::hasTable('financial_folio_night_assessments')) {
            $taxAllocations = DB::table('financial_folio_night_assessments')
                ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                ->orderBy('stay_date')->get(['folio_entry_id', 'stay_date', 'status',
                    'gross_minor', 'vat_minor', 'room_revenue_minor',
                    'folio_credit_minor', 'benefit_kind'])
                ->map(fn ($r) => [
                    'folioEntryId' => (string) $r->folio_entry_id,
                    'stayDate' => $r->stay_date, 'status' => $r->status,
                    'grossMinor' => (int) $r->gross_minor,
                    'vatMinor' => (int) $r->vat_minor,
                    'roomRevenueMinor' => (int) $r->room_revenue_minor,
                    'folioCreditMinor' => (int) $r->folio_credit_minor,
                    'benefitKind' => $r->benefit_kind,
                ])->all();
        }
        $adjustments = DB::table('folio_adjustments')
            ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
            ->orderBy('id')->get(['id', 'kind', 'reason', 'amount_minor'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'kind' => $r->kind, 'description' => $r->reason,
                'amountMinor' => (int) $r->amount_minor,
            ])->all();
        $payments = DB::table('folio_payment_records as p')
            ->leftJoin('folio_settlement_verifications as v', function ($join): void {
                $join->on('v.payment_record_id', '=', 'p.id')
                    ->on('v.hotel_id', '=', 'p.hotel_id');
            })
            ->where('p.hotel_id', $hotel->id)->where('p.folio_id', $folio->id)
            ->orderBy('p.id')->get(['p.id', 'p.method', 'p.reference',
                'p.amount_minor', 'p.status', 'v.status as verification_status',
                'v.id as verification_id', 'v.prepared_by as verification_prepared_by',
                'v.evidence_kind as verification_evidence_kind',
                'v.evidence_reference as verification_evidence_reference'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'method' => $r->method,
                'reference' => $r->reference, 'amountMinor' => (int) $r->amount_minor,
                'status' => $r->status, 'verificationStatus' => $r->verification_status,
                'verificationId' => $r->verification_id === null ? null : (string) $r->verification_id,
                'verificationPreparedBy' => $r->verification_prepared_by === null ? null : (string) $r->verification_prepared_by,
                'evidenceKind' => $r->verification_evidence_kind,
                'evidenceReference' => $r->verification_evidence_reference,
            ])->all();
        $allocations = DB::table('folio_settlement_allocations')
            ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
            ->orderBy('id')->get(['id', 'payment_record_id', 'folio_entry_id',
                'payer_kind', 'payer_reference', 'amount_minor'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'paymentId' => (string) $r->payment_record_id,
                'folioEntryId' => $r->folio_entry_id === null ? null : (string) $r->folio_entry_id,
                'payerKind' => $r->payer_kind, 'payerReference' => $r->payer_reference,
                'amountMinor' => (int) $r->amount_minor,
            ])->all();

        $refunds = DB::table('folio_refund_requests as r')
            ->leftJoin('folio_refund_disbursement_evidence as d', function ($join): void {
                $join->on('d.refund_request_id', '=', 'r.id')
                    ->on('d.hotel_id', '=', 'r.hotel_id');
            })
            ->where('r.hotel_id', $hotel->id)->where('r.folio_id', $folio->id)
            ->orderBy('r.id')->get(['r.id', 'r.payment_record_id', 'r.amount_minor',
                'r.reason', 'r.status', 'r.requested_by', 'r.reviewed_by',
                'd.id as evidence_id', 'd.status as evidence_status',
                'd.external_reference', 'd.recorded_by as evidence_recorded_by',
                'd.reviewed_by as evidence_reviewed_by'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'paymentId' => (string) $r->payment_record_id,
                'amountMinor' => (int) $r->amount_minor, 'reason' => $r->reason,
                'status' => $r->status,
                'requestedBy' => (string) $r->requested_by,
                'reviewedBy' => $r->reviewed_by === null ? null : (string) $r->reviewed_by,
                'evidenceRecordedBy' => $r->evidence_recorded_by === null ? null : (string) $r->evidence_recorded_by,
                'evidenceReviewedBy' => $r->evidence_reviewed_by === null ? null : (string) $r->evidence_reviewed_by,
                'evidenceId' => $r->evidence_id === null ? null : (string) $r->evidence_id,
                'evidenceStatus' => $r->evidence_status,
                'externalReference' => $r->external_reference,
            ])->all();

        $verified = 0;
        $pending = 0;
        foreach ($payments as $p) {
            // A manager-voided erroneous entry stays in audit history, but
            // cannot be treated as received money or a settlement blocker.
            if ($p['status'] === 'voided') {
                continue;
            }
            if ($p['status'] === 'staff_confirmed' && $p['verificationStatus'] === 'verified') {
                $verified += $p['amountMinor'];
            } else {
                $pending++;
            }
        }
        $allocated = 0;
        foreach ($allocations as $allocation) {
            $allocated += $allocation['amountMinor'];
        }
        $net = $summary['netRecordedChargesMinor'];
        $verifiedRefunds = 0;
        $unresolvedRefunds = 0;
        foreach ($refunds as $refund) {
            if (in_array($refund['status'], ['requested', 'approved'], true)) {
                if ($refund['status'] === 'approved' && $refund['evidenceStatus'] === 'verified') {
                    $verifiedRefunds += $refund['amountMinor'];
                } else {
                    $unresolvedRefunds++;
                }
            }
        }
        $unallocated = max(0, $verified - $allocated - $verifiedRefunds);
        $blockers = [];
        if ($net < 0) $blockers[] = 'Negative charges need a reviewed refund or correction.';
        if ($pending > 0) $blockers[] = 'Unverified or rejected payment evidence remains.';
        if ($net !== $allocated) $blockers[] = 'Verified payment allocations do not equal recorded charges.';
        if ($allocated > $verified) $blockers[] = 'Allocated funds exceed verified payment evidence.';
        // A deposit can be applied to charges or refunded, never both.
        // Check per payment as well as the aggregate to detect inconsistent
        // historical records without silently clamping an over-refund to zero.
        if ($verifiedRefunds > $verified - $allocated) {
            $blockers[] = 'Refunded and allocated funds exceed verified payment evidence.';
        }
        $dispositions = [];
        foreach ($allocations as $allocation) {
            $id = $allocation['paymentId'];
            $dispositions[$id] = ($dispositions[$id] ?? 0) + $allocation['amountMinor'];
        }
        foreach ($refunds as $refund) {
            if ($refund['status'] === 'approved' && $refund['evidenceStatus'] === 'verified') {
                $id = $refund['paymentId'];
                $dispositions[$id] = ($dispositions[$id] ?? 0) + $refund['amountMinor'];
            }
        }
        $availableByPayment = [];
        foreach ($payments as $payment) {
            if ($payment['status'] === 'staff_confirmed' && $payment['verificationStatus'] === 'verified') {
                $availableByPayment[$payment['id']] = $payment['amountMinor'];
            }
        }
        foreach ($dispositions as $id => $disposed) {
            if ($disposed > ($availableByPayment[$id] ?? 0)) {
                $blockers[] = 'A payment has allocations or refunds exceeding its verified funds.';
                break;
            }
        }
        if ($booking->lifecycle_state === 'no_show') {
            $blockers[] = 'No-show accounts use dedicated financial reconciliation, not guest checkout sign-off.';
        }
        if ($booking->lifecycle_state !== 'no_show' && config('financial_accounting.enable_live_folio_tax', false)) {
            $assessedEntries = array_column($taxAllocations, 'folioEntryId');
            foreach ($charges as $charge) {
                if ($charge['type'] === 'room_night'
                    && !in_array($charge['id'], $assessedEntries, true)) {
                    $blockers[] = 'Room-night tax allocations must be completed before settlement.';
                    break;
                }
            }
        }
        if ($unresolvedRefunds > 0) {
            $blockers[] = 'Outstanding refund requests require independently reviewed disbursement evidence.';
        }
        if ($unallocated > 0) {
            $blockers[] = 'Unallocated verified deposit remains; apply it or review a documented refund.';
        }
        if (Schema::hasTable('financial_folio_night_assessments')
            && DB::table('financial_folio_night_assessments')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->where('status', 'pending')->exists()) {
            $blockers[] = 'Pending room-night tax allocation must be reviewed.';
        }
        if (array_filter($payments, fn (array $p): bool => $p['method'] === 'paymongo') !== []) {
            foreach (app(\App\Services\Finance\GatewayDepositApplicationService::class)->findings($hotel, $folio) as $finding) {
                $blockers[] = 'Gateway deposit integrity requires finance review: '.$finding.'.';
            }
        }
        $signed = DB::table('folio_settlement_signoffs')->where('hotel_id', $hotel->id)
            ->where('folio_id', $folio->id)->first();

        // Compare the CURRENT financial facts with the immutable snapshot.
        // Do not compare presentation-only fields such as "signed" or dates.
        $facts = [
            'charges' => $charges, 'adjustments' => $adjustments,
            'payments' => $payments, 'allocations' => $allocations,
            'refunds' => $refunds, 'taxAllocations' => $taxAllocations,
            'netRecordedChargesMinor' => $net,
            'verifiedPaymentsMinor' => $verified,
            'verifiedAllocatedMinor' => $allocated,
            'verifiedRefundsMinor' => $verifiedRefunds,
        ];
        $integrity = true;
        if ($signed !== null) {
            $saved = json_decode($signed->statement_snapshot, true);
            if (!is_array($saved)
                || !hash_equals($signed->snapshot_sha256,
                    hash('sha256', $signed->statement_snapshot))) {
                $integrity = false;
            } else {
                foreach ($facts as $field => $value) {
                    if (!array_key_exists($field, $saved) || $saved[$field] !== $value) {
                        $integrity = false;
                        break;
                    }
                }
            }
            if (!$integrity) {
                $blockers[] = 'Signed statement does not match the original immutable financial snapshot.';
            }
        }
        // Operational cashier status is presentation-only. NEVER include it in
        // signed financial facts: later shift reconciliation is not a folio edit.
        $cashShiftContexts = Schema::hasTable('cashier_shift_receipts')
            && Schema::hasTable('cashier_shifts')
            && Schema::hasColumn('cashier_shift_receipts', 'reservation_record_id')
            && Schema::hasColumn('cashier_shifts', 'cashier_id')
            && Schema::hasColumn('cashier_shifts', 'reviewed_by')
            ? DB::table('cashier_shift_receipts as receipt')
            ->join('cashier_shifts as shift', function ($join): void {
                $join->on('shift.id', '=', 'receipt.shift_id')
                    ->on('shift.hotel_id', '=', 'receipt.hotel_id');
            })
            ->leftJoin('users as cashier', 'cashier.id', '=', 'shift.cashier_id')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'shift.reviewed_by')
            ->where('receipt.hotel_id', $hotel->id)
            ->where('receipt.reservation_record_id', $bookingId)
            ->get(['receipt.payment_id', 'shift.id as shift_id', 'shift.status',
                'shift.cashier_id', 'cashier.name as cashier_name',
                'shift.reviewed_by', 'reviewer.name as reviewer_name'])
            ->keyBy('payment_id') : collect();
        $paymentActors = Schema::hasTable('users')
            ? DB::table('folio_payment_records as payment')
            ->leftJoin('users as recorder', 'recorder.id', '=', 'payment.recorded_by')
            ->leftJoin('folio_settlement_verifications as verification', function ($join): void {
                $join->on('verification.payment_record_id', '=', 'payment.id')
                    ->on('verification.hotel_id', '=', 'payment.hotel_id');
            })
            ->leftJoin('users as preparer', 'preparer.id', '=', 'verification.prepared_by')
            ->leftJoin('users as payment_reviewer', 'payment_reviewer.id', '=', 'payment.reviewed_by')
            ->leftJoin('users as evidence_reviewer', 'evidence_reviewer.id', '=', 'verification.reviewed_by')
            ->where('payment.hotel_id', $hotel->id)
            ->where('payment.folio_id', $folio->id)
            ->get(['payment.id', 'payment.recorded_by', 'recorder.name as recorder_name',
                'preparer.name as preparer_name', 'payment_reviewer.name as payment_reviewer_name',
                'evidence_reviewer.name as evidence_reviewer_name'])
            ->keyBy('id') : collect();
        $paymentHandoff = array_values(array_map(function (array $payment) use ($cashShiftContexts, $paymentActors): array {
            $shift = $cashShiftContexts->get((int) $payment['id']);
            $actors = $paymentActors->get((int) $payment['id']);
            $status = $payment['method'] === 'cash'
                ? ($shift?->status ?? 'unlinked') : 'not_applicable';
            return [
                'paymentId' => $payment['id'],
                'recordedBy' => $actors === null ? null : (string) $actors->recorded_by,
                'recordedByName' => $actors?->recorder_name,
                'paymentReviewedByName' => $actors?->payment_reviewer_name,
                'evidenceReviewedByName' => $actors?->evidence_reviewer_name,
                'verificationPreparedByName' => $actors?->preparer_name,
                'cashShiftId' => $shift === null ? null : (string) $shift->shift_id,
                'cashierId' => $shift === null ? null : (string) $shift->cashier_id,
                'cashShiftStatus' => $status,
                'cashierName' => $shift?->cashier_name,
                'reconciledByName' => $shift?->reviewer_name,
                'reconciledBy' => $shift?->reviewed_by === null
                    ? null : (string) $shift->reviewed_by,
            ];
        }, $payments));

        $response = [
            'hotelId' => (string) $hotel->id,
            'bookingId' => (string) $bookingId,
            'folioId' => (string) $folio->id,
            'reservationReference' => $booking->reference,
            'checkIn' => CarbonImmutable::parse($booking->check_in)->toDateString(),
            'checkOut' => CarbonImmutable::parse($booking->check_out)->toDateString(),
            'status' => $booking->lifecycle_state, 'currency' => $folio->currency,
            'charges' => $charges, 'adjustments' => $adjustments,
            'taxAllocations' => $taxAllocations,
            'payments' => $payments, 'cashShiftContexts' => $paymentHandoff,
            'allocations' => $allocations,
            'refunds' => $refunds, 'verifiedRefundsMinor' => $verifiedRefunds,
            'netRecordedChargesMinor' => $net,
            'verifiedPaymentsMinor' => $verified,
            'verifiedAllocatedMinor' => $allocated,
            'unallocatedVerifiedDepositsMinor' => $unallocated,
            'remainingMinor' => $net - $allocated,
            'blockers' => $blockers, 'canSignOff' => $blockers === [],
            'signed' => $signed !== null,
            'signedSnapshotIntegrity' => $integrity,
            'signedSnapshotSha256' => $signed?->snapshot_sha256,
            'signedAt' => $signed?->signed_at,
            'signedBy' => $signed === null ? null : (string) $signed->approved_by,
            'isTaxInvoice' => false, 'bankOrGatewayApiVerified' => false,
            'paymentEvidenceIndependentlyReviewed' => $pending === 0
                && !DB::table('folio_settlement_verifications as v')
                    ->join('folio_payment_records as p', function ($join): void {
                        $join->on('v.payment_record_id', '=', 'p.id')->on('v.hotel_id', '=', 'p.hotel_id');
                    })
                    ->where('v.hotel_id', $hotel->id)->where('v.folio_id', $folio->id)
                    ->where('v.status', 'verified')->where(function ($query): void {
                        $query->whereColumn('v.reviewed_by', 'v.prepared_by')
                            ->orWhereColumn('v.reviewed_by', 'p.recorded_by');
                    })->exists(),
            'requiresIndependentPaymentReview' => PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId),
            'settlementWorkflowEnabled' => (bool) config('financial_accounting.enable_verified_settlement', false),
            'simplifiedCashierModeEnabled' => (bool) config('financial_accounting.simplified_cashier_mode', false),
        ];
        // Operational checkout is not an independently signed settlement.
        // Expose the original receipt evidence and its integrity only as
        // read-only audit metadata, never as immutable folio financial facts.
        $cashCheckout = Schema::hasTable('simplified_cash_checkout_audits')
            ? DB::table('simplified_cash_checkout_audits as record')
                ->leftJoin('users as actor', 'actor.id', '=', 'record.performed_by')
                ->where('record.hotel_id', $hotel->id)
                ->where('record.reservation_record_id', $bookingId)
                ->first(['record.*', 'actor.name as actor_name'])
            : null;
        $response['routineCashCheckoutAudit'] = $cashCheckout === null ? null : [
            'performedBy' => (string) $cashCheckout->performed_by,
            'performedByName' => $cashCheckout->actor_name,
            'checkedOutAt' => (string) $cashCheckout->checked_out_at,
            'recordedChargesMinor' => (int) $cashCheckout->recorded_charges_minor,
            'netCashMinor' => (int) $cashCheckout->net_cash_minor,
            'receiptCount' => (int) $cashCheckout->receipt_count,
            'integrityValid' => hash_equals((string) $cashCheckout->receipt_snapshot_sha256,
                hash('sha256', (string) $cashCheckout->receipt_snapshot)),
            'isIndependentFinancialSettlement' => false,
        ];
        $readiness = app(SimplifiedCashCheckoutPolicy::class)->readiness($hotel, $bookingId, $response);
        $response['routineCashCheckoutEligible'] = $readiness['eligible'];
        $response['routineCashCheckoutReason'] = $readiness['reason'];
        $consolidated = app(ConsolidatedCheckoutPolicy::class);
        $response['consolidatedOperationalCheckout'] = $consolidated->hasConsolidatedCollection($hotel, $bookingId)
            ? $consolidated->readiness($hotel, $bookingId, $response) : null;
        return $response;
    }
}
