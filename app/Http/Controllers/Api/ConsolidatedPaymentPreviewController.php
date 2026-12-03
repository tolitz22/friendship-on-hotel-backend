<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConsolidatedPaymentPreviewController
{
    public function __invoke(Request $request, Hotel $hotel, string $booking, FolioAccountingService $accounting): JsonResponse
    {
        $input = $request->validate([
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);
        return response()->json($this->plan($hotel, $booking, $accounting, $input))
            ->header('Cache-Control', 'private, no-store');
    }

    public function plan(Hotel $hotel, string $booking, FolioAccountingService $accounting, array $input): array
    {
        return DB::transaction(function () use ($hotel, $booking, $accounting, $input): array {
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $booking)->exists(), 404);
            $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $booking)->value('group_reservation_id');
            $ids = $group === null ? [(int) $booking] : DB::table('group_reservation_members')
                ->where('hotel_id', $hotel->id)->where('group_reservation_id', $group)
                ->orderBy('position')->orderBy('reservation_record_id')->pluck('reservation_record_id')->all();
            abort_unless(count($ids) > 0 && in_array((int) $booking, array_map('intval', $ids), true), 409);
            $records = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->whereIn('id', $ids)->get()->keyBy('id');
            $folios = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                ->whereIn('reservation_record_id', $ids)->get()->keyBy('reservation_record_id');
            $available = 0;
            $rooms = [];
            $blockers = [];
            foreach ($ids as $id) {
                $record = $records->get($id);
                $folio = $folios->get($id);
                if (!$record || !$folio) {
                    $blockers[] = 'A linked room has no available folio.';
                    continue;
                }
                if ($folio->currency !== $input['currency']) {
                    $blockers[] = 'Mixed or mismatched currency requires separate financial review.';
                    continue;
                }
                $summary = $accounting->summaryFor($folio);
                $net = (int) $summary['netRecordedChargesMinor'];
                $confirmed = (int) $summary['staffConfirmedPaymentsMinor'];
                $pending = (int) $summary['pendingReviewPaymentsMinor'];
                $due = max(0, $net - $confirmed);
                if ($pending > 0) $blockers[] = 'Existing pending payment evidence must be resolved before collecting again.';
                if ($net < 0 || $confirmed > $net) $blockers[] = 'An excess payment or negative balance requires reconciliation.';
                if (DB::table('folio_refund_requests')->where('hotel_id', $hotel->id)
                    ->where('folio_id', $folio->id)->whereIn('status', ['requested', 'approved'])->exists()) {
                    $blockers[] = 'Refund activity requires separate reconciliation.';
                }
                if (DB::table('folio_payment_records as p')->join('folio_settlement_verifications as v', function ($join): void {
                    $join->on('v.payment_record_id', '=', 'p.id')->on('v.hotel_id', '=', 'p.hotel_id');
                })->where('p.hotel_id', $hotel->id)->where('p.folio_id', $folio->id)
                    ->where('p.status', 'staff_confirmed')->where('v.status', 'rejected')->exists()) {
                    $blockers[] = 'Rejected payment verification requires reconciliation.';
                }
                if ($due > 0 && (!in_array($record->lifecycle_state, ['confirmed', 'checked_in'], true)
                    || DB::table('folio_settlement_signoffs')->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->exists())) {
                    $blockers[] = 'An outstanding room is not eligible for routine collection.';
                }
                $available += $due;
                $rooms[] = ['bookingId' => (string) $id, 'folioId' => (string) $folio->id,
                    'reference' => $record->reference, 'outstandingMinor' => $due, 'allocationMinor' => 0];
            }
            $amount = (int) $input['amountMinor'];
            if ($amount > $available) $blockers[] = 'Payment exceeds total outstanding recorded room charges.';
            $blockers = array_values(array_unique($blockers));
            if (!$blockers) {
                $remaining = $amount;
                foreach ($rooms as &$room) {
                    $room['allocationMinor'] = min($remaining, $room['outstandingMinor']);
                    $remaining -= $room['allocationMinor'];
                }
                unset($room);
                abort_unless($remaining === 0, 409, 'Payment allocation does not reconcile.');
            }
            $facts = ['hotelId' => (string) $hotel->id, 'bookingId' => (string) $ids[0],
                'groupId' => $group === null ? null : (string) $group, 'currency' => $input['currency'],
                'amountMinor' => $amount, 'outstandingMinor' => $available, 'rooms' => $rooms];
            return ['data' => $facts + [
                'requestedBookingId' => $booking, 'canCollect' => !$blockers, 'blockers' => $blockers,
                'previewFingerprint' => !$blockers ? hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)) : null,
            ], 'meta' => ['readOnly' => true, 'postsTransactions' => false,
                'collectionEnabled' => (bool) config('financial_accounting.consolidated_collection_enabled', false),
                'shiftlessCashEnabled' => (bool) config('financial_accounting.consolidated_shiftless_cash_enabled', false),
                'allocationOrder' => 'booking_room_position', 'independentVerificationClaimed' => false]];
        }, 3);
    }
}
