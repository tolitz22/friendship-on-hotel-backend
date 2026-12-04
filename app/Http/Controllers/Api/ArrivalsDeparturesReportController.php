<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ArrivalsDeparturesReportController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = $input['date'];
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $today = CarbonImmutable::today($zone)->toDateString();
        $hotelId = $hotel->id;
        $rows = DB::table('reservation_records as b')
            ->leftJoin('guests as g', function ($join): void {
                $join->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id');
            })->leftJoin('rooms as r', function ($join): void {
                $join->on('r.id', '=', 'b.assigned_room_id')->on('r.hotel_id', '=', 'b.hotel_id');
            })->leftJoin('room_types as rt', function ($join): void {
                $join->on('rt.id', '=', 'b.room_type_id')->on('rt.hotel_id', '=', 'b.hotel_id');
            })->leftJoin('group_reservation_members as gm', function ($join): void {
                $join->on('gm.reservation_record_id', '=', 'b.id')->on('gm.hotel_id', '=', 'b.hotel_id');
            })->leftJoin('group_reservations as grp', function ($join): void {
                $join->on('grp.id', '=', 'gm.group_reservation_id')->on('grp.hotel_id', '=', 'b.hotel_id');
            })
            ->where('b.hotel_id', $hotelId)
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in', 'checked_out'])
            ->where('b.check_in', '<=', $date)->where('b.check_out', '>=', $date)
            ->orderBy('b.id')->limit(5001)
            ->get(['b.id', 'b.reference', 'b.check_in', 'b.check_out', 'b.lifecycle_state',
                'g.id as guest_id', 'g.first_name', 'g.last_name', 'g.email', 'g.phone',
                'r.number as room_number', 'rt.name as room_type', 'grp.reference as group_reference']);
        abort_if($rows->count() > 5000, 422, 'Too many room reservations for a single report.');

        $arrivals = []; $departures = []; $inHouse = []; $stayovers = [];
        $forecast = $date > $today;
        foreach ($rows as $record) {
            // Past dates use recorded stays, not unfulfilled confirmations.
            // Today's and future rosters include expected confirmed arrivals.
            $status = $record->lifecycle_state;
            if (($date < $today && $status === 'confirmed') || ($forecast && $status === 'checked_out')) {
                continue;
            }
            $entry = [
                'id' => (string) $record->id, 'reference' => (string) $record->reference,
                'groupReference' => $record->group_reference,
                'guestId' => $record->guest_id === null ? null : (string) $record->guest_id,
                'guestName' => $record->guest_id === null ? null : trim($record->first_name.' '.$record->last_name),
                'email' => $record->email, 'phone' => $record->phone,
                'roomNumber' => $record->room_number === null ? null : (string) $record->room_number,
                'roomType' => $record->room_type,
                'checkIn' => (string) $record->check_in, 'checkOut' => (string) $record->check_out,
                'status' => $status,
            ];
            if ($record->check_in === $date) $arrivals[] = $entry;
            if ($record->check_out === $date) $departures[] = $entry;

            // Night overlap is half-open: a departing guest does not occupy
            // that night's room inventory. Today includes expected arrivals;
            // a stay already checked out today must not appear in tonight's roster.
            if ($record->check_in <= $date && $date < $record->check_out
                && !($date >= $today && $status === 'checked_out')) {
                $inHouse[] = $entry;
                if ($record->check_in < $date) $stayovers[] = $entry;
            }
        }
        $rooms = DB::table('rooms')->where('hotel_id', $hotelId)->pluck('id');
        $blocked = DB::table('room_inventory_blocks')->where('hotel_id', $hotelId)
            ->whereIn('room_id', $rooms)->where('is_active', true)
            ->where('check_in', '<=', $date)->where('check_out', '>', $date)
            ->distinct()->count('room_id');
        $capacity = max(0, $rooms->count() - $blocked);
        $guestCount = static fn (array $entries): int => collect($entries)->pluck('guestId')->filter()->unique()->count();

        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'date' => $date, 'today' => $today,
            'arrivals' => $arrivals, 'departures' => $departures, 'inHouse' => $inHouse,
            'summary' => [
                'arrivals' => count($arrivals),
                'arrivalsCheckedIn' => count(array_filter($arrivals, fn ($r) => in_array($r['status'], ['checked_in', 'checked_out'], true))),
                'arrivalGuests' => $guestCount($arrivals),
                'departures' => count($departures),
                'departuresCheckedOut' => count(array_filter($departures, fn ($r) => $r['status'] === 'checked_out')),
                'departureGuests' => $guestCount($departures),
                'stayovers' => count($stayovers), 'stayoverGuests' => $guestCount($stayovers),
                'inHouse' => count($inHouse), 'capacity' => $capacity,
            ],
            'scope' => 'scheduled_dates_current_booking_status_and_current_inventory',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
