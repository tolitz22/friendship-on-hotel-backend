<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\FolioSettlementService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class ConsolidatedBookingBillController
{
    public function __invoke(Hotel $hotel, string $booking, FolioAccountingService $accounting, FolioSettlementService $settlement): JsonResponse
    {
        return DB::transaction(function () use ($hotel, $booking, $accounting, $settlement): JsonResponse {
            // Serialize the read with booking and financial writers that use the hotel lock.
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $booking)->exists(), 404);
            $groupId = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $booking)->value('group_reservation_id');
            $ids = $groupId === null ? [(int) $booking] : DB::table('group_reservation_members')
                ->where('hotel_id', $hotel->id)->where('group_reservation_id', $groupId)
                ->orderBy('position')->orderBy('reservation_record_id')->pluck('reservation_record_id')->all();
            $records = DB::table('reservation_records as b')
                ->leftJoin('rooms as r', fn ($j) => $j->on('r.id', '=', 'b.assigned_room_id')->on('r.hotel_id', '=', 'b.hotel_id'))
                ->leftJoin('room_types as t', fn ($j) => $j->on('t.id', '=', 'b.room_type_id')->on('t.hotel_id', '=', 'b.hotel_id'))
                ->where('b.hotel_id', $hotel->id)->whereIn('b.id', $ids)
                ->get(['b.*', 'r.number as room_number', 't.name as room_type_name'])->keyBy('id');
            abort_unless(count($ids) > 0 && count($ids) === $records->count() && $records->has((int) $booking), 409, 'Linked booking needs reconciliation.');
            $folios = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                ->whereIn('reservation_record_id', $ids)->get()->keyBy('reservation_record_id');
            $primary = $records->get($ids[0]);
            $totals = [];
            $rooms = [];
            $complete = true;
            $allSigned = true;
            $allClear = true;
            foreach ($ids as $id) {
                $record = $records->get($id);
                $folio = $folios->get($id);
                $room = [
                    'bookingId' => (string) $id, 'reference' => $record->reference,
                    'roomNumber' => $record->room_number, 'roomTypeName' => $record->room_type_name,
                    'status' => $record->lifecycle_state, 'checkIn' => (string) $record->check_in,
                    'checkOut' => (string) $record->check_out, 'isComplimentary' => (bool) $record->is_complimentary,
                    'folioId' => $folio === null ? null : (string) $folio->id,
                    'currency' => $folio?->currency, 'statement' => null,
                ];
                if ($folio === null) {
                    $complete = $allSigned = $allClear = false;
                    $rooms[] = $room;
                    continue;
                }
                $summary = $accounting->summaryFor($folio);
                $statement = $settlement->statement($hotel, (int) $id);
                $currency = $folio->currency;
                $amounts = [
                    'netRecordedChargesMinor' => (int) $statement['netRecordedChargesMinor'],
                    'staffConfirmedPaymentsMinor' => (int) $summary['staffConfirmedPaymentsMinor'],
                    'pendingReviewPaymentsMinor' => (int) $summary['pendingReviewPaymentsMinor'],
                    'verifiedPaymentsMinor' => (int) $statement['verifiedPaymentsMinor'],
                    'verifiedAllocatedMinor' => (int) $statement['verifiedAllocatedMinor'],
                    'verifiedRefundsMinor' => (int) $statement['verifiedRefundsMinor'],
                    'unallocatedVerifiedDepositsMinor' => (int) $statement['unallocatedVerifiedDepositsMinor'],
                    'remainingVerifiedAllocationMinor' => (int) $statement['remainingMinor'],
                    // Sum positive room balances separately: excess on one folio is not an allocation to another.
                    'outstandingRecordedChargesMinor' => max(0, (int) $statement['netRecordedChargesMinor'] - (int) $summary['staffConfirmedPaymentsMinor']),
                ];
                $totals[$currency] ??= ['currency' => $currency] + array_fill_keys(array_keys($amounts), 0);
                foreach ($amounts as $key => $amount) {
                    $totals[$currency][$key] += $amount;
                }
                $allSigned = $allSigned && $statement['signed'] && $statement['signedSnapshotIntegrity'];
                $allClear = $allClear && $statement['canSignOff'] && (!$statement['signed'] || $statement['signedSnapshotIntegrity']);
                $rooms[] = array_replace($room, ['statement' => $statement, 'amounts' => $amounts]);
            }

            $checkout = app(\App\Domain\Reservations\ConsolidatedCheckoutPolicy::class);
            $checkoutRooms = [];
            foreach ($rooms as $room) {
                $readiness = $room['statement'] === null
                    ? ['eligible' => false, 'reason' => 'Room folio unavailable.']
                    : $checkout->readiness($hotel, (int) $room['bookingId']);
                $checkoutRooms[] = ['bookingId' => $room['bookingId'], 'reference' => $room['reference'],
                    'financiallyEligible' => $readiness['eligible'], 'reason' => $readiness['reason']];
            }
            $receipts = DB::table('consolidated_payment_receipts as p')
                ->leftJoin('users as u', 'u.id', '=', 'p.actor_id')
                ->where('p.hotel_id', $hotel->id)->whereIn('p.booking_id', $ids)
                ->orderByDesc('p.id')->get(['p.*', 'u.name as actor_name'])
                ->map(function ($row): array {
                    $saved = json_decode($row->receipt_snapshot, true, 512, JSON_THROW_ON_ERROR);
                    return ['receiptId' => (string) $row->id, 'reference' => $row->reference,
                        'method' => $row->method, 'currency' => $row->currency,
                        'amountMinor' => (int) $row->amount_minor, 'actorName' => $row->actor_name,
                        'createdAt' => (string) $row->created_at,
                        'roomPayments' => $saved['roomPayments']];
                })->values();
            return response()->json(['data' => [
                'hotelId' => (string) $hotel->id,
                'bookingId' => (string) $primary->id,
                'requestedBookingId' => (string) $booking,
                'groupId' => $groupId === null ? null : (string) $groupId,
                'reference' => $primary->reference, 'roomCount' => count($rooms),
                'rooms' => $rooms, 'currencies' => array_values($totals), 'receipts' => $receipts,
                'checkout' => ['financiallyEligible' => $complete && collect($checkoutRooms)->every(fn ($r) => $r['financiallyEligible']), 'rooms' => $checkoutRooms],
                'complete' => $complete, 'allFoliosSigned' => $complete && $allSigned,
                'allFoliosFinanciallyClear' => $complete && $allClear,
            ], 'meta' => ['readOnly' => true, 'finalInvoice' => false,
                'postsTransactions' => false, 'crossRoomAllocationPerformed' => false]])
                ->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
