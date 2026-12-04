<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A staff-maintained provisional ledger. Staff confirmation is not bank or
 * processor settlement. All writes lock the folio row first.
 */
final class FolioAccountingService
{
    public function findFolio(Hotel $hotel, int $bookingId, bool $lock = false): object
    {
        abort_unless(DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->where('id', $bookingId)->exists(), 404);
        $query = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', $bookingId);
        $folio = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_unless($folio !== null, 404, 'This reservation has no priced folio.');
        return $folio;
    }

    public function summary(Hotel $hotel, int $bookingId): array
    {
        $folio = $this->findFolio($hotel, $bookingId);
        return $this->summaryFor($folio);
    }

    public function summaryFor(object $folio): array
    {
        $entries = app(ActiveFolioChargeReader::class)->amounts($folio);
        $adjustments = DB::table('folio_adjustments')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->get(['kind', 'amount_minor']);
        $payments = DB::table('folio_payment_records')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->get(['status', 'amount_minor', 'method']);

        $refunded = $payments->contains('method', 'paymongo')
            ? \App\Services\Finance\LiveBookingRefundService::postedPrincipal((int)$folio->hotel_id,(int)$folio->id) : 0;
        return $this->summarize($folio, $entries, $adjustments, $payments, $refunded);
    }

    /** @return Collection<int, array> */
    public function summariesForHotel(int $hotelId, Collection $folios): Collection
    {
        if ($folios->isEmpty()) {
            return collect();
        }

        $ids = $folios->pluck('id')->all();
        $reader = app(ActiveFolioChargeReader::class);
        $unrevised = $reader->unrevisedAmountsByFolio($hotelId, $ids);
        $adjustments = DB::table('folio_adjustments')->where('hotel_id', $hotelId)->whereIn('folio_id', $ids)
            ->get(['folio_id', 'kind', 'amount_minor'])->groupBy('folio_id');
        $payments = DB::table('folio_payment_records')->where('hotel_id', $hotelId)->whereIn('folio_id', $ids)
            ->get(['folio_id', 'status', 'amount_minor', 'method'])->groupBy('folio_id');
        $gatewayFolios=$payments->filter(fn($rows)=>$rows->contains('method','paymongo'))->keys()->all();
        $refunds=\App\Services\Finance\LiveBookingRefundService::postedPrincipalByFolio($hotelId,$gatewayFolios);

        return $folios->mapWithKeys(function (object $folio) use ($hotelId, $unrevised, $adjustments, $payments, $reader, $refunds): array {
            abort_unless((int) $folio->hotel_id === $hotelId, 404);
            $entries = $unrevised->get($folio->id) ?? $reader->amounts($folio);

            return [$folio->id => $this->summarize(
                $folio, $entries, $adjustments->get($folio->id, []), $payments->get($folio->id, []), (int)($refunds[$folio->id]??0),
            )];
        });
    }

    private function summarize(object $folio, iterable $entries, iterable $adjustments, iterable $payments, int $gatewayRefunded=0): array
    {
        // Using PHP integer sums avoids database-specific coercion of large DECIMAL values.
        $roomSubtotal = 0;
        foreach ($entries as $entry) {
            $roomSubtotal = $this->checkedAdd($roomSubtotal, (int) $entry->amount_minor);
        }
        $debits = 0;
        $credits = 0;
        foreach ($adjustments as $entry) {
            if ($entry->kind === 'debit') {
                $debits = $this->checkedAdd($debits, (int) $entry->amount_minor);
            } else {
                $credits = $this->checkedAdd($credits, (int) $entry->amount_minor);
            }
        }
        $pending = 0;
        $staffConfirmed = 0;
        foreach ($payments as $payment) {
            if ($payment->status === 'pending_review') {
                $pending = $this->checkedAdd($pending, (int) $payment->amount_minor);
            } elseif ($payment->status === 'staff_confirmed') {
                $staffConfirmed = $this->checkedAdd($staffConfirmed, (int) $payment->amount_minor);
            }
        }
        $net = $this->checkedAdd($roomSubtotal, $debits) - $credits;
        // Preserve original gross payment evidence; the provisional collectible
        // amount must exclude already returned gateway principal.
        $staffConfirmed = max(0,$staffConfirmed-$gatewayRefunded);
        return [
            'folioId' => (string) $folio->id,
            'currency' => $folio->currency,
            'roomSubtotalMinor' => $roomSubtotal,
            'additionalDebitsMinor' => $debits,
            'creditsMinor' => $credits,
            'netRecordedChargesMinor' => $net,
            'pendingReviewPaymentsMinor' => $pending,
            'staffConfirmedPaymentsMinor' => $staffConfirmed,
            'provisionalDifferenceMinor' => $net - $staffConfirmed,
            'taxesCalculated' => false,
            'feesCalculated' => false,
            'finalPayableTotalKnown' => false,
            'bankOrGatewayVerified' => false,
            'isSettled' => false,
        ];
    }

    public function assertNotSigned(Hotel $hotel, object $folio): void
    {
        // Under simplified cashier mode a guest may check out before the
        // cashier shift is independently reconciled. The folio must still be
        // locked against ordinary after-checkout payment edits and refunds.
        if (config('financial_accounting.simplified_cashier_mode', false)
            && DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $folio->reservation_record_id)
                ->where('lifecycle_state', 'checked_out')->exists()) {
            throw new HttpException(409,
                'Checked-out guest account is locked. Use an independently approved financial correction.');
        }
        if (Schema::hasTable('folio_settlement_signoffs')
            && DB::table('folio_settlement_signoffs')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->exists()) {
            throw new HttpException(409, 'Folio has an immutable settlement sign-off. Use reviewed post-checkout corrections.');
        }
    }

    public function adjust(Hotel $hotel, int $bookingId, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $actor, $input): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $folio = $this->findFolio($hotel, $bookingId, true);
            $this->assertNotSigned($hotel, $folio);
            abort_if(DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->where('lifecycle_state', 'no_show')->exists(), 409,
                'Use the dedicated no-show financial review to adjust this account.');
            if (!empty($input['routineIncidental'])) {
                if (!Schema::hasColumn('folio_adjustments', 'is_routine_incidental')) {
                    throw new HttpException(409, 'Incidental charge migration is required before adding this service.');
                }
                // The dedicated front-desk incidental route is the only route
                // that may set this server-owned classification.
                $booking = DB::table('reservation_records')
                    ->where('hotel_id', $hotel->id)->where('id', $bookingId)
                    ->lockForUpdate()->first();
                if ($booking === null || !in_array($booking->lifecycle_state,
                    ['confirmed', 'checked_in'], true)) {
                    throw new HttpException(409, 'Additional charges are only available before checkout.');
                }
                if ($input['kind'] !== 'debit') {
                    throw new HttpException(422, 'Routine incidental charges cannot reduce the guest bill.');
                }
            }
            $fingerprintFields = [
                $bookingId, $input['kind'], (int) $input['amountMinor'], trim($input['reason']),
            ];
            // Preserve hashes of older pre-incidental adjustment requests.
            if (!empty($input['routineIncidental'])) {
                $fingerprintFields[] = 'routine_incidental_v1';
            }
            $fingerprint = $this->fingerprint($fingerprintFields);
            $previous = DB::table('folio_adjustments')->where('hotel_id', $hotel->id)
                ->where('request_key', $input['requestKey'])->first();
            if ($previous !== null) {
                if (! hash_equals($previous->payload_sha256, $fingerprint)) {
                    throw new HttpException(409, 'Adjustment key is already used for different details.');
                }
                return ['id' => (string) $previous->id, 'replayed' => true];
            }
            if ($input['kind'] === 'credit' && app(\App\Services\Finance\TaxAwareDispositionGuard::class)->applies($folio)) {
                throw new HttpException(409, 'Tax-aware room charge credits require an independently reviewed tax correction.');
            }
            $id = DB::table('folio_adjustments')->insertGetId([
                'hotel_id' => $hotel->id,
                'folio_id' => $folio->id,
                'request_key' => $input['requestKey'],
                'payload_sha256' => $fingerprint,
                'kind' => $input['kind'],
                ...(Schema::hasColumn('folio_adjustments', 'is_routine_incidental')
                    ? ['is_routine_incidental' => !empty($input['routineIncidental'])]
                    : []),
                'amount_minor' => $input['amountMinor'],
                'reason' => trim($input['reason']),
                'actor_id' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            return ['id' => (string) $id, 'replayed' => false];
        }, 3);
    }

    /** Display provisional payment records before money is collected again.
     * These are evidence records, not proof that cash or bank funds were received.
     */
    public function paymentSafety(Hotel $hotel, int $bookingId, ?string $method = null,
        ?int $amountMinor = null): array
    {
        $folio = $this->findFolio($hotel, $bookingId);
        $records = DB::table('folio_payment_records as payment')
            ->leftJoin('users as staff', 'staff.id', '=', 'payment.recorded_by')
            ->leftJoin('folio_payment_duplicate_overrides as dup_override', function ($join): void {
                $join->on('dup_override.payment_record_id', '=', 'payment.id')
                    ->on('dup_override.hotel_id', '=', 'payment.hotel_id');
            })
            ->leftJoin('users as approver', 'approver.id', '=', 'dup_override.approved_by')
            ->where('payment.hotel_id', $hotel->id)->where('payment.folio_id', $folio->id)
            ->orderByDesc('payment.id')->limit(40)
            ->get(['payment.id', 'payment.reference', 'payment.method',
                'payment.amount_minor', 'payment.status', 'payment.created_at',
                'staff.name as recorded_by_name',
                'dup_override.reason as override_reason',
                'approver.name as override_approved_by_name']);
        $recentMatches = $records->filter(fn (object $p): bool =>
            $method !== null && $amountMinor !== null
            && $p->method === $method && (int) $p->amount_minor === $amountMinor
            && in_array($p->status, ['pending_review', 'staff_confirmed'], true)
            && $p->created_at >= now()->subHours(24)->toDateTimeString());
        return [
            'currency' => $folio->currency, 'payments' => $records->map(fn (object $p): array => [
                'id' => (string) $p->id, 'reference' => $p->reference,
                'method' => $p->method, 'amountMinor' => (int) $p->amount_minor,
                'status' => $p->status, 'createdAt' => (string) $p->created_at,
                'recordedByName' => $p->recorded_by_name,
                'duplicateExceptionReason' => $p->override_reason,
                'duplicateApprovedByName' => $p->override_approved_by_name,
            ])->values()->all(),
            'recentMatchingPaymentIds' => $recentMatches->pluck('id')->map(fn ($v): string => (string) $v)->values()->all(),
            'hasMore' => DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->count() > 40,
            'provisionalOnly' => true,
        ];
    }

    private function matchingPayment(Hotel $hotel, object $folio, array $input): ?object
    {
        return DB::table('folio_payment_records')
            ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
            ->where('method', $input['method'])->where('amount_minor', $input['amountMinor'])
            ->whereIn('status', ['pending_review', 'staff_confirmed'])
            ->where('created_at', '>=', now()->subHours(24))
            ->orderByDesc('id')->first();
    }

    public function voidPayment(Hotel $hotel, int $bookingId, int $paymentId,
        int $actor, string $key, string $reason): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $paymentId, $actor, $key, $reason): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $folio = $this->findFolio($hotel, $bookingId, true);
            $this->assertNotSigned($hotel, $folio);
            $prior = DB::table('folio_payment_voids')->where('hotel_id', $hotel->id)
                ->where('request_key', $key)->first();
            if ($prior !== null) {
                if ((int) $prior->payment_record_id !== $paymentId || $prior->reason !== $reason
                    || (int) $prior->voided_by !== $actor) {
                    throw new HttpException(409, 'Void request key has already been used with different details.');
                }
                return ['paymentId' => (string) $paymentId, 'status' => 'voided', 'replayed' => true];
            }
            $payment = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->where('id', $paymentId)->lockForUpdate()->first();
            abort_unless($payment !== null, 404);
            if (! in_array($payment->status, ['pending_review', 'staff_confirmed', 'rejected'], true)) {
                throw new HttpException(409, 'Only unallocated, unsigned payment evidence may be voided.');
            }
            if ((int) $payment->recorded_by === $actor) {
                throw new HttpException(403, 'Another hotel administrator must authorize voiding this payment.');
            }
            // A day-close journal cannot be reopened by changing a payment
            // evidence status. A documented correction process is required.
            if (Schema::hasTable('financial_day_closes')) {
                $businessDate = \Carbon\CarbonImmutable::parse(
                    (string) $payment->created_at, config('app.timezone', 'UTC')
                )->setTimezone($hotel->timezone ?: 'Asia/Manila')->toDateString();
                if (DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
                    ->where('business_date', '>=', $businessDate)->exists()) {
                    throw new HttpException(409,
                        'Financial business day is already closed. Use a reviewed correction journal.');
                }
            }
            foreach (['folio_settlement_verifications', 'folio_settlement_allocations',
                'folio_refund_requests'] as $table) {
                if (DB::table($table)->where('hotel_id', $hotel->id)
                    ->where('payment_record_id', $paymentId)->exists()) {
                    throw new HttpException(409,
                        'Payment already has verification, allocation or refund activity. Use reviewed finance correction.');
                }
            }
            $cash = DB::table('cashier_shift_receipts as receipt')
                ->join('cashier_shifts as shift', function ($join): void {
                    $join->on('shift.id', '=', 'receipt.shift_id')
                        ->on('shift.hotel_id', '=', 'receipt.hotel_id');
                })->where('receipt.hotel_id', $hotel->id)
                ->where('receipt.payment_id', $paymentId)
                ->first(['receipt.shift_id', 'shift.status']);
            if ($payment->method === 'cash' && $cash === null) {
                $evidence = app(ConsolidatedCheckoutPolicy::class)->shiftlessEvidence($hotel, $bookingId, [
                    'id' => (string) $payment->id, 'method' => $payment->method,
                    'amountMinor' => (int) $payment->amount_minor, 'status' => $payment->status,
                    'verificationStatus' => null,
                ]);
                abort_unless($evidence !== null, 409, 'Cash receipt evidence is missing. Use reviewed finance correction.');
                $receipt = DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
                    ->where('id', $evidence['consolidatedReceiptId'])->first();
                $snapshot = json_decode($receipt->receipt_snapshot, true, 512, JSON_THROW_ON_ERROR);
                abort_unless(count($snapshot['roomPayments']) === 1, 409,
                    'A shared multi-room receipt requires an atomic reviewed correction; do not void one allocation separately.');
                abort_if(DB::table('reservation_records')->where('hotel_id', $hotel->id)
                    ->where('id', $bookingId)->where('lifecycle_state', 'checked_out')->exists(), 409,
                    'Checked-out guest accounts require a reviewed correction.');
            } elseif ($payment->method === 'cash' && $cash->status !== 'open') {
                throw new HttpException(409,
                    'Cash receipt belongs to a closed shift. Flag and reconcile the shift through finance review.');
            }
            DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('id', $paymentId)->update(['status' => 'voided', 'updated_at' => now()]);
            DB::table('folio_payment_voids')->insert([
                'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                'payment_record_id' => $paymentId, 'voided_by' => $actor,
                'request_key' => $key, 'reason' => $reason,
                'original_status' => $payment->status, 'created_at' => now(),
            ]);
            if ($cash !== null) {
                DB::table('cashier_shift_events')->insert([
                    'hotel_id' => $hotel->id, 'shift_id' => $cash->shift_id,
                    'actor_id' => $actor, 'event' => 'payment_voided',
                    'details' => json_encode([
                        'paymentId' => (string) $paymentId, 'bookingId' => (string) $bookingId,
                        'amountMinor' => (int) $payment->amount_minor, 'reason' => $reason,
                    ], JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);
            }
            return ['paymentId' => (string) $paymentId, 'status' => 'voided', 'replayed' => false];
        }, 3);
    }

    public function recordPayment(Hotel $hotel, int $bookingId, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $actor, $input): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $folio = $this->findFolio($hotel, $bookingId, true);
            $this->assertNotSigned($hotel, $folio);
            $reference = trim($input['reference']);
            $fingerprint = $this->fingerprint([
                $bookingId, $input['method'], $reference, (int) $input['amountMinor'],
            ]);
            $previous = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('request_key', $input['requestKey'])->first();
            if ($previous !== null) {
                if (! hash_equals($previous->payload_sha256, $fingerprint)) {
                    throw new HttpException(409, 'Payment key is already used for different details.');
                }
                if ((int) $previous->recorded_by !== $actor) {
                    throw new HttpException(409, 'Payment request key belongs to a different staff account.');
                }
                return ['id' => (string) $previous->id, 'status' => $previous->status, 'replayed' => true];
            }
            if (Schema::hasTable('consolidated_payment_receipts') && DB::table('consolidated_payment_receipts')
                ->where('hotel_id', $hotel->id)->where('method', $input['method'])->where('reference', $reference)->exists()) {
                throw new HttpException(409, 'Payment reference already recorded as a consolidated receipt.');
            }
            if (Schema::hasTable('group_payment_receipts') && DB::table('group_payment_receipts')->where('hotel_id', $hotel->id)
                ->where('method', $input['method'])->where('reference', $reference)->exists()) {
                throw new HttpException(409, 'Payment reference already recorded as a group receipt.');
            }
            if (DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('method', $input['method'])->where('reference', $reference)->exists()) {
                throw new HttpException(409, 'Payment reference already recorded for this hotel and method.');
            }
            $matching = $this->matchingPayment($hotel, $folio, $input);
            if ($matching !== null) {
                if (empty($input['duplicateOverrideReason'])
                    || ! ($input['duplicateOverrideAuthorized'] ?? false)) {
                    throw new HttpException(409, 'Possible duplicate payment #'.$matching->id
                        .' already recorded for this booking. Review the existing payment before recording another.');
                }
                if (mb_strlen(trim($input['duplicateOverrideReason'])) < 12) {
                    throw new HttpException(422, 'Explain why the guest made a second payment (at least 12 characters).');
                }
            }
            // Recording a received bank transfer is the authorized staff attestation.
            // Independent settlement evidence and exceptional workflows remain separate.
            $autoConfirm = $input['method'] === 'bank_transfer'
                && !PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId);
            $status = $autoConfirm ? 'staff_confirmed' : 'pending_review';
            $id = DB::table('folio_payment_records')->insertGetId([
                'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                'request_key' => $input['requestKey'], 'payload_sha256' => $fingerprint,
                'method' => $input['method'], 'reference' => $reference,
                'amount_minor' => $input['amountMinor'], 'status' => $status,
                'reviewed_by' => $autoConfirm ? $actor : null,
                'review_note' => $autoConfirm ? 'Receipt attested by recording staff; not independent bank verification.' : null,
                'recorded_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($matching !== null) {
                DB::table('folio_payment_duplicate_overrides')->insert([
                    'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                    'payment_record_id' => $id, 'matched_payment_id' => $matching->id,
                    'approved_by' => $actor,
                    'reason' => trim($input['duplicateOverrideReason']),
                    'created_at' => now(),
                ]);
            }
            return ['id' => (string) $id, 'status' => $status, 'replayed' => false];
        }, 3);
    }

    public function review(Hotel $hotel, int $bookingId, int $paymentId, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $paymentId, $actor, $input): array {
            // Serialize cash evidence confirmation with drawer closure and reconciliation.
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $folio = $this->findFolio($hotel, $bookingId, true);
            $this->assertNotSigned($hotel, $folio);
            $payment = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->where('id', $paymentId)->lockForUpdate()->first();
            abort_unless($payment !== null, 404);
            if ($payment->status !== 'pending_review') {
                throw new HttpException(409, 'Only pending payment records may be reviewed.');
            }
            if ($payment->method === 'bank_transfer' && (int) $payment->recorded_by === $actor
                && $input['decision'] === 'confirm'
                && PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId)) {
                throw new HttpException(403, 'Bank transfer confirmation requires a different administrator.');
            }

            DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('id', $paymentId)->update([
                    'status' => $input['decision'] === 'confirm' ? 'staff_confirmed' : 'rejected',
                    'reviewed_by' => $actor, 'review_note' => trim($input['note']),
                    'updated_at' => now(),
                ]);
            return ['id' => (string) $paymentId,
                'status' => $input['decision'] === 'confirm' ? 'staff_confirmed' : 'rejected'];
        }, 3);
    }

    public function entries(Hotel $hotel, int $bookingId): array
    {
        $folio = $this->findFolio($hotel, $bookingId);
        return [
            'summary' => $this->summaryFor($folio),
            'requiresIndependentPaymentReview' => PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId),
            'adjustments' => DB::table('folio_adjustments')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->orderBy('id')->get()
                ->map(fn (object $row): array => [
                    'id' => (string) $row->id, 'kind' => $row->kind,
                    'amountMinor' => (int) $row->amount_minor,
                    'reason' => $row->reason, 'actorId' => (string) $row->actor_id,
                    'createdAt' => $row->created_at,
                ])->values(),
            'payments' => DB::table('folio_payment_records as payment')
                ->leftJoin('users as recorder', 'recorder.id', '=', 'payment.recorded_by')
                ->leftJoin('folio_payment_voids as voids', function ($join): void {
                    $join->on('voids.payment_record_id', '=', 'payment.id')
                        ->on('voids.hotel_id', '=', 'payment.hotel_id');
                })
                ->leftJoin('users as voider', 'voider.id', '=', 'voids.voided_by')
                ->where('payment.hotel_id', $hotel->id)
                ->where('payment.folio_id', $folio->id)->orderBy('payment.id')
                ->get(['payment.*', 'recorder.name as recorder_name',
                    'voider.name as voider_name', 'voids.reason as void_reason'])
                ->map(fn (object $row): array => [
                    'id' => (string) $row->id, 'method' => $row->method,
                    'reference' => $row->reference, 'amountMinor' => (int) $row->amount_minor,
                    'status' => $row->status, 'recordedBy' => (string) $row->recorded_by,
                    'recordedByName' => $row->recorder_name,
                    'voidedByName' => $row->voider_name, 'voidReason' => $row->void_reason,
                    'reviewedBy' => $row->reviewed_by === null ? null : (string) $row->reviewed_by,
                    'reviewNote' => $row->review_note, 'createdAt' => $row->created_at,
                ])->values(),
        ];
    }

    /**
     * Credit the full room subtotal and release inventory only when no money or
     * manual adjustment has ever been recorded. Not a refund.
     */
    public function cancelUnpaidPriced(Hotel $hotel, int $bookingId, int $actor): array
    {
        return DB::transaction(function () use ($hotel, $bookingId, $actor): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->lockForUpdate()->first();
            $snapshot = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->first();
            abort_unless($snapshot !== null, 404);
            DB::table('room_types')->where('hotel_id', $hotel->id)
                ->where('id', $snapshot->room_type_id)->lockForUpdate()->firstOrFail();

            $booking = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->lockForUpdate()->first();
            abort_unless($booking !== null, 404);
            if ($booking->lifecycle_state !== 'confirmed') {
                throw new HttpException(409, 'Only confirmed reservations may be cancelled.');
            }
            if (now($hotel->timezone ?: 'Asia/Manila')->toDateString() >= $booking->check_in) {
                throw new HttpException(409, 'A priced cancellation after arrival requires manual financial review.');
            }

            $folio = $this->findFolio($hotel, $bookingId, true);
            $this->assertNotSigned($hotel, $folio);
            app(\App\Services\Finance\TaxAwareDispositionGuard::class)->assertUnpaidCancellation($folio);
            if (Schema::hasTable('reservation_pricing_revisions')
                && DB::table('reservation_pricing_revisions')->where('hotel_id', $hotel->id)
                    ->where('folio_id', $folio->id)->exists()) {
                throw new HttpException(409, 'Revised folios require reviewed cancellation reconciliation.');
            }
            // Once financial journals have been linked to a priced room night,
            // cancellation must use an explicit append-only accounting reversal.
            if (DB::table('financial_folio_night_assessments')
                ->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->exists()) {
                throw new HttpException(409, 'Accounting has been assessed for this folio; use reviewed financial reversals before cancellation.');
            }
            if (DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->exists()) {
                throw new HttpException(409, 'Payment evidence exists; a refund/reconciliation workflow is required.');
            }
            if (DB::table('folio_adjustments')->where('hotel_id', $hotel->id)
                ->where('folio_id', $folio->id)->exists()) {
                throw new HttpException(409, 'Adjusted folios require manual cancellation reconciliation.');
            }

            $summary = $this->summaryFor($folio);
            $amount = $summary['roomSubtotalMinor'];
            if ($amount > 0) {
                DB::table('folio_adjustments')->insert([
                    'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                    'request_key' => 'auto-cancel-booking-'.$bookingId,
                    'payload_sha256' => $this->fingerprint([$bookingId, 'cancel', $amount]),
                    'kind' => 'credit',
                    'amount_minor' => $amount,
                    'reason' => 'Full room-charge reversal for unpaid pre-arrival cancellation',
                    'actor_id' => $actor,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->update(['lifecycle_state' => 'cancelled', 'updated_at' => now()]);
            DB::table('reservation_booking_events')->insert([
                'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId,
                'actor_id' => $actor, 'event_type' => 'cancelled_priced_unpaid',
                'old_state' => 'confirmed', 'new_state' => 'cancelled',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return [
                'id' => (string) $bookingId,
                'status' => 'cancelled',
                'roomChargesReversedMinor' => $amount,
                'refundIssued' => false,
            ];
        }, 3);
    }

    private function fingerprint(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    private function checkedAdd(int $left, int $right): int
    {
        if ($right < 0 || $left > PHP_INT_MAX - $right) {
            throw new HttpException(422, 'Financial values exceed supported accounting limits.');
        }
        return $left + $right;
    }
}
