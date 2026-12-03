<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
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
            'method' => ['required', 'in:bank_transfer'],
            'reference' => ['required', 'string', 'min:3', 'max:120', 'regex:/\\S/u'],
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'previewFingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $actor = (int) $request->user()->id;
        $reference = trim($input['reference']);
        $fingerprint = hash('sha256', json_encode([
            $booking, $actor, $input['method'], $reference, (int) $input['amountMinor'],
            $input['currency'], $input['previewFingerprint'],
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
            $parts = [];
            $posted = 0;
            foreach ($plan['rooms'] as $room) {
                $amount = $room['allocationMinor'];
                if ($amount === 0) continue;
                $childKey = 'cb-'.hash('sha256', $input['requestKey'].':'.$room['bookingId']);
                $childReference = 'CB-'.hash('sha256', $reference.':'.$room['bookingId']);
                // These references are internal identifiers, not separate bank transfers.
                $result = $accounting->recordPayment($hotel, (int) $room['bookingId'], $actor, [
                    'requestKey' => $childKey, 'method' => $input['method'],
                    'reference' => $childReference, 'amountMinor' => $amount,
                ]);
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
                'independentVerificationClaimed' => false];
            DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)->where('id', $receiptId)
                ->update(['receipt_snapshot' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
            return response()->json(['data' => $receipt + ['replayed' => false]], 201);
        }, 3);
    }
}
