<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\CashierShiftService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConsolidatedPaymentController
{
    public function __invoke(Request $request, Hotel $hotel, string $booking, FolioAccountingService $accounting, ConsolidatedPaymentPreviewController $planner): JsonResponse
    {
        abort_unless(config('financial_accounting.consolidated_collection_enabled', false), 403, 'Consolidated collection is not enabled.');
        $input = $request->validate([
            'requestKey' => ['required', 'string', 'min:8', 'max:100'],
            'method' => ['required', 'in:bank_transfer,cash'],
            'shiftId' => ['sometimes', 'prohibited_unless:method,cash', 'integer', 'min:1'],
            'cashTenderedMinor' => ['sometimes', 'prohibited_unless:method,cash', 'required_with:changeGivenMinor', 'integer', 'min:1', 'max:100000000000'],
            'changeGivenMinor' => ['sometimes', 'prohibited_unless:method,cash', 'required_with:cashTenderedMinor', 'integer', 'min:0', 'max:100000000000'],
            'reference' => ['required', 'string', 'min:3', 'max:120', 'regex:/\\S/u'],
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'previewFingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $hasTender = isset($input['cashTenderedMinor']);
        abort_if($hasTender !== isset($input['changeGivenMinor']), 422, 'Enter both tender and change or neither.');
        if ($hasTender) {
            abort_unless((int) $input['cashTenderedMinor'] - (int) $input['changeGivenMinor'] === (int) $input['amountMinor'], 422, 'Tender minus change must equal the payment.');
        }
        $actor = (int) $request->user()->id;
        $reference = trim($input['reference']);
        $fingerprint = hash('sha256', json_encode([
            $booking, $actor, $input['method'], $reference, (int) $input['amountMinor'],
            $input['currency'], $input['previewFingerprint'],
            isset($input['shiftId']) ? (int) $input['shiftId'] : null,
            isset($input['cashTenderedMinor']) ? (int) $input['cashTenderedMinor'] : null,
            isset($input['changeGivenMinor']) ? (int) $input['changeGivenMinor'] : null,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($hotel, $booking, $accounting, $planner, $input, $actor, $reference, $fingerprint): JsonResponse {
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $booking)->exists(), 404);
            $previous = DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
                ->where('request_key', $input['requestKey'])->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload_sha256, $fingerprint), 409, 'Receipt request key belongs to different payment details.');
                return response()->json(['data' => json_decode($previous->receipt_snapshot, true, 512, JSON_THROW_ON_ERROR) + ['replayed' => true]]);
            }
            abort_if(DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
                ->where('method', $input['method'])->where('reference', $reference)->exists(), 409, 'Receipt reference is already recorded.');
            abort_if(DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                ->where('method', $input['method'])->where('reference', $reference)->exists(), 409, 'Payment reference is already recorded.');
            if (Schema::hasTable('group_payment_receipts')) {
                abort_if(DB::table('group_payment_receipts')->where('hotel_id', $hotel->id)
                    ->where('method', $input['method'])->where('reference', $reference)->exists(), 409, 'Group receipt reference is already recorded.');
            }
            $plan = $planner->plan($hotel, $booking, $accounting, $input)['data'];
            abort_unless($plan['canCollect'] && $plan['previewFingerprint'] !== null
                && hash_equals($plan['previewFingerprint'], $input['previewFingerprint']), 409, 'Allocation changed. Review the current bill before recording payment.');
            $shiftless = $input['method'] === 'cash' && !isset($input['shiftId']);
            if ($shiftless) {
                abort_unless(config('financial_accounting.consolidated_shiftless_cash_enabled', false), 409, 'An open cashier shift is required.');
                abort_if(isset($input['cashTenderedMinor']), 422, 'Shift-free collection records only net cash received.');
                abort_if(config('financial_accounting.cashier_shifts_enabled', false) && DB::table('cashier_shifts')->where('hotel_id', $hotel->id)->where('cashier_id', $actor)
                    ->where('status', 'open')->exists(), 409, 'Use your existing open cashier shift.');
                abort_if(config('financial_accounting.enable_live_folio_tax', false), 409, 'Shift-free cash requires separate tax accounting acceptance.');
            }
            if ($input['method'] === 'cash' && !$shiftless) {
                abort_unless(config('financial_accounting.cashier_shifts_enabled', false), 409, 'Cashier shifts are disabled. Record net cash without a drawer.');
                $shift = DB::table('cashier_shifts')->where('hotel_id', $hotel->id)
                    ->where('id', (int) $input['shiftId'])->lockForUpdate()->first();
                abort_unless($shift && (int) $shift->cashier_id === $actor && $shift->status === 'open', 403, 'Use your own open cashier shift.');
                abort_unless($shift->currency === $input['currency'], 409, 'Cashier shift currency does not match the bill.');
            }
            $parts = [];
            $posted = 0;
            foreach ($plan['rooms'] as $room) {
                $amount = $room['allocationMinor'];
                if ($amount === 0) continue;
                $childKey = 'cb-'.hash('sha256', $input['requestKey'].':'.$room['bookingId']);
                $childReference = 'CB-'.hash('sha256', $reference.':'.$room['bookingId']);
                // Internal identifiers represent portions of one physical collection.
                $payload = ['requestKey' => $childKey, 'method' => $input['method'],
                    'reference' => $childReference, 'amountMinor' => $amount];
                if ($input['method'] === 'cash' && !$shiftless) {
                    // Attribute the entire physical change to the first portion only.
                    // Across drawer receipts, tender and change sum to the actual collection.
                    if (isset($input['cashTenderedMinor'])) {
                        $change = $posted === 0 ? (int) $input['changeGivenMinor'] : 0;
                        $payload['cashTenderedMinor'] = $amount + $change;
                        $payload['changeGivenMinor'] = $change;
                    }
                    $result = app(CashierShiftService::class)->receive($hotel, $actor,
                        (int) $input['shiftId'], (int) $room['bookingId'], $payload);
                    $result['id'] = $result['paymentId'];
                } else {
                    $result = $accounting->recordPayment($hotel, (int) $room['bookingId'], $actor, $payload);
                    if ($shiftless) {
                        abort_if(\App\Domain\Reservations\PaymentReviewPolicy::requiresIndependentReview($hotel, (int) $room['bookingId']), 409, 'Shift-free cash is unavailable under independent review policy.');
                        DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('id', $result['id'])
                            ->where('status', 'pending_review')->update(['status' => 'staff_confirmed', 'reviewed_by' => $actor,
                                'review_note' => 'Net cash attested by recording staff without a drawer; not independently verified.', 'updated_at' => now()]);
                        $result['status'] = 'staff_confirmed';
                    }
                }
                abort_if($result['replayed'], 409, 'Unexpected existing room payment. Reconciliation required.');
                $parts[] = ['bookingId' => $room['bookingId'], 'folioId' => $room['folioId'],
                    'paymentId' => $result['id'], 'amountMinor' => $amount, 'status' => $result['status'],
                    'internalReference' => $childReference];
                $posted += $amount;
            }
            abort_unless($posted === (int) $input['amountMinor'], 409, 'Recorded payment distribution does not reconcile.');
            $receiptId = DB::table('consolidated_payment_receipts')->insertGetId([
                'hotel_id' => $hotel->id, 'booking_id' => (int) $plan['bookingId'], 'actor_id' => $actor,
                'request_key' => $input['requestKey'], 'method' => $input['method'], 'reference' => $reference,
                'payload_sha256' => $fingerprint, 'amount_minor' => $posted, 'currency' => $input['currency'],
                'receipt_snapshot' => '{}', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = ['receiptId' => (string) $receiptId, 'hotelId' => (string) $hotel->id,
                'bookingId' => $plan['bookingId'], 'reference' => $reference, 'method' => $input['method'],
                'currency' => $input['currency'], 'amountMinor' => $posted, 'roomPayments' => $parts,
                'independentVerificationClaimed' => false,
                'shiftId' => isset($input['shiftId']) ? (string) $input['shiftId'] : null,
                'cashCustody' => $shiftless ? 'staff_attested_no_drawer' : ($input['method'] === 'cash' ? 'cashier_shift' : 'not_applicable'),
                'cashTenderedMinor' => isset($input['cashTenderedMinor']) ? (int) $input['cashTenderedMinor'] : null,
                'changeGivenMinor' => isset($input['changeGivenMinor']) ? (int) $input['changeGivenMinor'] : null];
            DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)->where('id', $receiptId)
                ->update(['receipt_snapshot' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
            $state = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $plan['bookingId'])->value('lifecycle_state');
            DB::table('reservation_booking_events')->insert([
                'hotel_id' => $hotel->id, 'reservation_record_id' => (int) $plan['bookingId'],
                'actor_id' => $actor, 'event_type' => 'consolidated_payment_recorded',
                'old_state' => $state, 'new_state' => $state,
                'note' => 'Consolidated receipt #'.$receiptId.' recorded across '.count($parts).' room account(s).',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json(['data' => $receipt + ['replayed' => false]], 201);
        }, 3);
    }
}
