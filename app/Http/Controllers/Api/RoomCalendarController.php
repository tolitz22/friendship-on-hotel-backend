<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Read-only, hotel-scoped room-by-day booking inventory.
 * Departure date is exclusive; unassigned bookings are NOT room occupancy.
 */
final class RoomCalendarController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after:start'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'floor' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'room_type_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:32'],
            'group_id' => ['sometimes', 'integer', 'min:1'],
            'booking_status' => ['sometimes', 'string', 'max:64', 'not_in:cancelled,no_show'],
        ]);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $input['start']);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $input['end']);
        abort_unless($from && $until && $from->diffInDays($until) <= 31, 422,
            'A calendar request must cover 1 to 31 nights.');

        $rooms = DB::table('rooms as rm')
            ->join('room_types as rt', function ($join): void {
                $join->on('rt.id', '=', 'rm.room_type_id')
                    ->on('rt.hotel_id', '=', 'rm.hotel_id');
            })
            ->where('rm.hotel_id', $hotel->id);
        if (isset($input['group_id'])) {
            abort_unless(DB::table('group_reservations')->where('hotel_id', $hotel->id)
                ->where('id', $input['group_id'])->exists(), 404);
            $assignedGroupRoomIds = DB::table('group_reservation_members as gm')
                ->join('reservation_records as booking', function ($join): void {
                    $join->on('booking.id', '=', 'gm.reservation_record_id')
                        ->on('booking.hotel_id', '=', 'gm.hotel_id');
                })
                ->where('gm.hotel_id', $hotel->id)
                ->where('gm.group_reservation_id', $input['group_id'])
                ->whereNotNull('booking.assigned_room_id')
                ->pluck('booking.assigned_room_id')->unique()->all();
            $previousRooms = DB::table('reservation_room_transfers as transfer')
                ->join('group_reservation_members as member', function ($join): void {
                    $join->on('member.reservation_record_id', '=', 'transfer.reservation_record_id')->on('member.hotel_id', '=', 'transfer.hotel_id');
                })->where('transfer.hotel_id', $hotel->id)->where('member.group_reservation_id', $input['group_id'])
                ->pluck('transfer.from_room_id')->all();
            $rooms->whereIn('rm.id', array_unique(array_merge($assignedGroupRoomIds, $previousRooms)));
        }
        if (isset($input['floor'])) $rooms->where('rm.floor_number', $input['floor']);
        if (isset($input['room_type_id'])) $rooms->where('rm.room_type_id', $input['room_type_id']);
        if (isset($input['search']) && trim($input['search']) !== '') {
            $rooms->where('rm.number', 'like', '%'.addcslashes(trim($input['search']), '%_\\').'%');
        }
        // Flag legacy inconsistent groups without changing operational occupancy.
        $mixedGroups = DB::table('group_reservation_members as member')
            ->join('reservation_records as record', function ($join): void {
                $join->on('record.id', '=', 'member.reservation_record_id')
                    ->on('record.hotel_id', '=', 'member.hotel_id');
            })
            ->where('member.hotel_id', $hotel->id)
            ->groupBy('member.group_reservation_id')
            ->havingRaw("COUNT(DISTINCT COALESCE(record.lifecycle_state, 'unknown')) > 1")
            ->pluck('member.group_reservation_id')->all();
        $mixedBookingIds = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
            ->whereIn('group_reservation_id', $mixedGroups)->pluck('reservation_record_id')->all();

        // Match rooms before pagination, but keep all occupancy records for those
        // rooms so the display filter cannot weaken overlap or availability checks.
        if (isset($input['booking_status'])) {
            $matching = DB::table('reservation_records')
                ->where('hotel_id', $hotel->id)
                ->where('check_in', '<', $input['end'])->where('check_out', '>', $input['start']);
            if ($input['booking_status'] === 'needs_review') {
                $matching->whereIn('id', $mixedBookingIds)->where(function ($query): void {
                    $query->whereNull('lifecycle_state')->orWhereNotIn('lifecycle_state', ['cancelled', 'no_show']);
                });
            } else {
                $matching->whereNotIn('id', $mixedBookingIds);
                if ($input['booking_status'] === 'unknown') {
                    $matching->whereNull('lifecycle_state');
                } else {
                    $matching->where('lifecycle_state', $input['booking_status']);
                }
            }
            $matchingBookings = $matching->get(['id', 'assigned_room_id', 'check_in', 'check_out']);
            $matchingRoomIds = $this->bookingSegments($hotel, $matchingBookings, $input)
                ->pluck('assigned_room_id')->unique()->values()->all();
            $rooms->whereIn('rm.id', $matchingRoomIds);
        }
        $page = $rooms->orderBy('rm.number')->orderBy('rm.id')
            ->select('rm.id', 'rm.number', 'rm.floor_number', 'rm.room_type_id', 'rm.color', 'rt.name as room_type_name')
            ->paginate((int) ($input['per_page'] ?? 30));

        $roomIds = $page->getCollection()->pluck('id')->all();
        $bookings = count($roomIds) ? DB::table('reservation_records as rr')
            ->leftJoin('guests as guest', function ($join): void {
                $join->on('guest.id', '=', 'rr.guest_id')->on('guest.hotel_id', '=', 'rr.hotel_id');
            })
            ->leftJoin('group_reservation_members as gm', function ($join): void {
                $join->on('gm.reservation_record_id', '=', 'rr.id')
                    ->on('gm.hotel_id', '=', 'rr.hotel_id');
            })
            ->leftJoin('group_reservations as grp', function ($join): void {
                $join->on('grp.id', '=', 'gm.group_reservation_id')
                    ->on('grp.hotel_id', '=', 'gm.hotel_id');
            })
            ->where('rr.hotel_id', $hotel->id)
            ->where(function ($query) use ($hotel, $roomIds): void {
                $query->whereIn('rr.assigned_room_id', $roomIds)->orWhereIn('rr.id',
                    DB::table('reservation_room_transfers')->where('hotel_id', $hotel->id)
                        ->whereIn('from_room_id', $roomIds)->select('reservation_record_id'));
            })
            ->where('rr.check_in', '<', $input['end'])
            ->where('rr.check_out', '>', $input['start'])
            ->where(function ($q): void {
                $q->whereNull('rr.lifecycle_state')
                    ->orWhereNotIn('rr.lifecycle_state', ['cancelled', 'no_show']);
            })
            ->orderBy('rr.check_in')->get([
                'rr.id', 'rr.reference', 'rr.assigned_room_id', 'rr.check_in', 'rr.check_out', 'rr.lifecycle_state', 'rr.is_complimentary',
                'guest.first_name as guest_first_name', 'guest.last_name as guest_last_name',
                'grp.id as group_id', 'grp.reference as group_reference', 'grp.name as group_name',
            ]) : collect();

        $bookings = $this->bookingSegments($hotel, $bookings, $input, array_map('strval', $roomIds));

        $blocks = count($roomIds) ? DB::table('room_inventory_blocks')
            ->where('hotel_id', $hotel->id)->whereIn('room_id', $roomIds)
            ->where('is_active', true)->where('check_in', '<', $input['end'])
            ->where('check_out', '>', $input['start'])->orderBy('check_in')
            ->get(['id', 'room_id', 'check_in', 'check_out', 'reason']) : collect();

        $unassigned = DB::table('reservation_records')
            ->where('hotel_id', $hotel->id)->whereNull('assigned_room_id')
            ->where('check_in', '<', $input['end'])->where('check_out', '>', $input['start'])
            ->where(function ($q): void {
                $q->whereNull('lifecycle_state')
                    ->orWhereNotIn('lifecycle_state', ['cancelled', 'checked_out', 'no_show']);
            })->count();

        // Unassigned group stays are a reservation queue, not physical
        // occupancy. Keep identities and group reference visible to reception.
        $unassignedGroupQuery = DB::table('reservation_records as b')
            ->join('group_reservation_members as member', function ($join): void {
                $join->on('member.reservation_record_id', '=', 'b.id')
                    ->on('member.hotel_id', '=', 'b.hotel_id');
            })
            ->join('group_reservations as grp', function ($join): void {
                $join->on('grp.id', '=', 'member.group_reservation_id')
                    ->on('grp.hotel_id', '=', 'member.hotel_id');
            })
            ->leftJoin('guests as g', function ($join): void {
                $join->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id');
            })
            ->where('b.hotel_id', $hotel->id)->whereNull('b.assigned_room_id')
            ->where('b.check_in', '<', $input['end'])
            ->where('b.check_out', '>', $input['start'])
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in']);
        if (isset($input['group_id'])) {
            $unassignedGroupQuery->where('member.group_reservation_id', $input['group_id']);
        }
        $unassignedGroupTotal = (clone $unassignedGroupQuery)->count();
        $unassignedGroupRows = $unassignedGroupQuery->orderBy('b.check_in')
            ->orderBy('b.id')->limit(50)->get([
                'b.id', 'b.reference', 'b.check_in', 'b.check_out',
                'b.lifecycle_state', 'b.is_complimentary', 'grp.id as group_id', 'grp.reference as group_reference',
                'grp.name as group_name', 'g.first_name', 'g.last_name',
            ]);

        return response()->json([
            'data' => [
                'hotelId' => (string) $hotel->id,
                'start' => $input['start'], 'end' => $input['end'],
                'focusedGroupId' => isset($input['group_id']) ? (string) $input['group_id'] : null,
                'rooms' => $page->getCollection()->map(fn ($r): array => [
                    'id' => (string) $r->id,
                    'number' => $r->number,
                    'color' => $r->color,
                    'floor' => $r->floor_number === null ? null : (int) $r->floor_number,
                    'roomTypeId' => (string) $r->room_type_id,
                    'roomTypeName' => $r->room_type_name,
                ])->values(),
                'bookings' => $bookings->map(fn ($r): array => [
                    'id' => (string) $r->id, 'reference' => $r->reference,
                    'roomId' => (string) $r->assigned_room_id,
                    'checkIn' => $r->check_in, 'checkOut' => $r->check_out,
                    'status' => in_array((string) $r->id, array_map('strval', $mixedBookingIds), true) ? 'needs_review' : $r->lifecycle_state,
                    'roomStatus' => $r->lifecycle_state,
                    'isComplimentary' => (bool) $r->is_complimentary,
                    'groupId' => $r->group_id === null ? null : (string) $r->group_id,
                    'groupReference' => $r->group_reference,
                    'groupName' => $r->group_name,
                    'guestName' => $r->guest_first_name !== null
                        ? trim($r->guest_first_name.' '.($r->guest_last_name ?? '')) : null,
                ])->values(),
                'blocks' => $blocks->map(fn ($r): array => [
                    'id' => (string) $r->id, 'roomId' => (string) $r->room_id,
                    'checkIn' => $r->check_in, 'checkOut' => $r->check_out,
                    'reason' => $r->reason,
                ])->values(),
                'unassignedBookings' => $unassigned,
                'unassignedGroupBookings' => $unassignedGroupRows->map(fn ($row): array => [
                    'bookingId' => (string) $row->id, 'reference' => $row->reference,
                    'groupId' => (string) $row->group_id,
                    'groupReference' => $row->group_reference, 'groupName' => $row->group_name,
                    'guestName' => $row->first_name === null ? null
                        : trim($row->first_name.' '.($row->last_name ?? '')),
                    'checkIn' => $row->check_in, 'checkOut' => $row->check_out,
                    'status' => $row->lifecycle_state,
                    'isComplimentary' => (bool) $row->is_complimentary,
                ])->values(),
                'unassignedGroupTotal' => $unassignedGroupTotal,
                'unassignedGroupTruncated' => $unassignedGroupTotal > 50,
            ],
            'meta' => [
                'page' => $page->currentPage(), 'perPage' => $page->perPage(),
                'total' => $page->total(), 'totalPages' => $page->lastPage(),
                'readOnly' => true,
                'checkoutDateExclusive' => true,
                'isActualPhysicalOccupancyEvidence' => false,
            ],
        ]);
    }

    private function bookingSegments(Hotel $hotel, \Illuminate\Support\Collection $bookings, array $input, ?array $visibleRoomIds = null): \Illuminate\Support\Collection
    {
        $transfers = DB::table('reservation_room_transfers')->where('hotel_id', $hotel->id)
            ->whereIn('reservation_record_id', $bookings->pluck('id')->all())->orderBy('id')->get()->groupBy('reservation_record_id');
        return $bookings->flatMap(function ($booking) use ($transfers, $visibleRoomIds, $input) {
            $segments = [];
            $start = \Carbon\CarbonImmutable::parse($booking->check_in)->toDateString();
            $end = \Carbon\CarbonImmutable::parse($booking->check_out)->toDateString();
            foreach ($transfers->get($booking->id, collect()) as $move) {
                $date = \Carbon\CarbonImmutable::parse($move->effective_date)->toDateString();
                if ($date > $start) {
                    $segment = clone $booking;
                    $segment->assigned_room_id = $move->from_room_id;
                    $segment->check_in = $start; $segment->check_out = min($date, $end);
                    $segments[] = $segment;
                }
                $start = max($start, $date);
            }
            $last = clone $booking;
            $last->check_in = $start; $last->check_out = $end;
            $segments[] = $last;
            return array_values(array_filter($segments, fn ($segment) => $segment->assigned_room_id !== null
                && ($visibleRoomIds === null || in_array((string) $segment->assigned_room_id, $visibleRoomIds, true))
                && $segment->check_in < $segment->check_out && $segment->check_in < $input['end'] && $segment->check_out > $input['start']));
        });

    }
}
