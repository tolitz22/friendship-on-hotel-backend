<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;

/** Read-only history of persisted booking events, including linked rooms. */
final class ReservationHistoryReader
{
    public function read(Hotel $hotel, string $booking, int $perPage): array
    {
        abort_unless(DB::table('reservation_records')
            ->where('hotel_id', $hotel->id)->where('id', $booking)->exists(), 404);

        $groupId = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', $booking)->value('group_reservation_id');
        $ids = $groupId === null ? [$booking] : DB::table('group_reservation_members')
            ->where('hotel_id', $hotel->id)->where('group_reservation_id', $groupId)
            ->pluck('reservation_record_id')->all();
        // Return only existing members of this hotel, using opaque string IDs.
        $ids = DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->whereIn('id', $ids)->orderBy('id')->pluck('id')
            ->map(fn ($id): string => (string) $id)->all();
        abort_unless(in_array($booking, $ids, true), 404);

        $page = DB::table('reservation_booking_events')
            ->join('reservation_records as b', function ($join): void {
                $join->on('b.id', '=', 'reservation_booking_events.reservation_record_id')
                    ->on('b.hotel_id', '=', 'reservation_booking_events.hotel_id');
            })
            ->leftJoin('rooms as r', function ($join): void {
                $join->on('r.id', '=', 'b.assigned_room_id')->on('r.hotel_id', '=', 'b.hotel_id');
            })
            ->leftJoin('room_types as rt', function ($join): void {
                $join->on('rt.id', '=', 'b.room_type_id')->on('rt.hotel_id', '=', 'b.hotel_id');
            })
            ->leftJoin('users as audit_actor','audit_actor.id','=','reservation_booking_events.actor_id')
            ->where('reservation_booking_events.hotel_id', $hotel->id)
            ->whereIn('reservation_booking_events.reservation_record_id', $ids)
            ->orderByDesc('reservation_booking_events.id')
            ->paginate($perPage, ['reservation_booking_events.*','audit_actor.name as actor_name','b.reference as booking_reference','r.number as current_room_number','rt.name as room_type_name']);

        return [
            'data' => $page->getCollection()->map(fn (object $event): array => [
                'id' => (string) $event->id,
                'reservationId' => (string) $event->reservation_record_id,
                'eventType' => $event->event_type,
                'bookingReference' => $event->booking_reference,
                'currentRoomNumber' => $event->current_room_number,
                'roomTypeName' => $event->room_type_name,
                'oldState' => $event->old_state,
                'newState' => $event->new_state,
                'actorId' => (string) $event->actor_id,
                'actorName' => $event->actor_name,
                'createdAt' => $event->created_at,
                'note' => $event->note ?? null,
                'confirmedDepartureAt' => isset($event->confirmed_departure_at)
                    ? \Carbon\CarbonImmutable::parse($event->confirmed_departure_at, 'UTC')
                        ->setTimezone($hotel->timezone ?: 'Asia/Manila')->format('Y-m-d H:i')
                    : null,
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
                'totalPages' => $page->lastPage(),
                'hotelId' => (string) $hotel->id,
                'reservationId' => (string) $booking,
                'groupId' => $groupId === null ? null : (string) $groupId,
                'memberBookingIds' => $ids,
            ],
        ];
    }
}
