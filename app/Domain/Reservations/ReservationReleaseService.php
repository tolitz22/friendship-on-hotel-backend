<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;

final class ReservationReleaseService
{
    public function __construct(private readonly ReservationBookingService $bookings) {}

    /**
     * Release all linked rooms in one transaction, without bypassing
     * per-room cancellation, no-show or financial disposition guards.
     */
    public function release(Hotel $hotel, int $actor, int $booking, string $target, bool $direct = false): array
    {
        return DB::transaction(function () use ($hotel, $actor, $booking, $target, $direct): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $booking)->value('group_reservation_id');
            $ids = $group === null ? collect([$booking]) : DB::table('group_reservation_members')
                ->where('hotel_id', $hotel->id)->where('group_reservation_id', $group)
                ->orderBy('reservation_record_id')->pluck('reservation_record_id');
            $records = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->whereIn('id', $ids)->orderBy('id')->get();
            abort_unless($records->contains(fn ($row) => (int) $row->id === $booking), 404);
            abort_unless($records->count() === $ids->count(), 409, 'Linked booking records need reconciliation.');
            abort_unless($records->every(fn ($row) => in_array($row->lifecycle_state, ['confirmed', $target], true)),
                409, 'All linked rooms must be confirmed or already in the requested state.');
            // Preserve strict retry behavior for the original non-direct endpoints.
            abort_if(!$direct && !$records->contains(fn ($row) => $row->lifecycle_state === 'confirmed'),
                409, 'The booking is already in the requested state.');

            $selected = null;
            $results = [];
            foreach ($records as $row) {
                $id = (int) $row->id;
                $priced = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                    ->where('reservation_record_id', $id)->exists();
                if ($row->lifecycle_state === $target) {
                    $result = ['id' => (string) $id, 'status' => $target];
                    if ($target === 'cancelled') $result['alreadyCancelled'] = true;
                    if ($target === 'no_show') $result['financialReviewRequired'] = $priced;
                } elseif ($direct && $priced) {
                    $result = app(FolioAccountingService::class)->cancelUnpaidPriced($hotel, $id, $actor);
                } else {
                    $result = $this->bookings->cancel($hotel, $actor, $id, $target === 'no_show');
                }
                $results[] = $result;
                if ($id === $booking) $selected = $result;
            }
            if ($group === null) return $selected;
            $result = [...$selected, 'groupId' => (string) $group, 'rooms' => $results];
            if ($target === 'no_show') {
                $result['financialReviewRequired'] = collect($results)->contains(fn ($room) => $room['financialReviewRequired'] ?? false);
            }
            return $result;
        }, 3);
    }
}
