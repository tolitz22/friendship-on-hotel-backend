<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RoomTypePerformanceReportController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'basis' => ['required', 'in:stay,booking'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        abort_unless($end->lte($start->addDays(93)), 422, 'Select up to 93 calendar days.');
        $today = CarbonImmutable::today($zone)->toDateString();
        $hotelId = $hotel->id;
        $currency = strtoupper($hotel->currency ?: 'PHP');
        $byStay = $input['basis'] === 'stay';

        $types = DB::table('room_types')->where('hotel_id', $hotelId)->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $rooms = DB::table('rooms')->where('hotel_id', $hotelId)->get(['id', 'room_type_id']);
        $roomsByType = $rooms->groupBy('room_type_id');
        $blocksByType = $byStay ? DB::table('room_inventory_blocks as b')
            ->join('rooms as r', function ($join): void {
                $join->on('r.id', '=', 'b.room_id')->on('r.hotel_id', '=', 'b.hotel_id');
            })->where('b.hotel_id', $hotelId)->where('b.is_active', true)
            ->where('b.check_in', '<', $end->toDateString())->where('b.check_out', '>', $start->toDateString())
            ->get(['b.room_id', 'b.check_in', 'b.check_out', 'r.room_type_id'])->groupBy('room_type_id') : collect();

        $rows = [];
        foreach ($types as $type) {
            $physical = $roomsByType->get($type->id, collect())->count();
            $capacity = null;
            if ($byStay) {
                $capacity = 0;
                $blocks = $blocksByType->get($type->id, collect());
                for ($day = $start; $day->lt($end); $day = $day->addDay()) {
                    $date = $day->toDateString();
                    $blocked = $blocks->filter(fn ($b) => $b->check_in <= $date && $date < $b->check_out)
                        ->pluck('room_id')->unique()->count();
                    $capacity += max(0, $physical - $blocked);
                }
            }
            $rows[$type->id] = ['roomTypeId' => (string) $type->id, 'roomTypeName' => $type->name,
                'sold' => 0, 'available' => $capacity, 'forecastNights' => 0,
                'roomRevenueMinor' => 0, 'missingRateCount' => 0];
        }

        $query = DB::table('reservation_records')->where('hotel_id', $hotelId)
            ->whereIn('lifecycle_state', ['confirmed', 'checked_in', 'checked_out']);
        if ($byStay) {
            $query->where('check_in', '<', $end->toDateString())->where('check_out', '>', $start->toDateString());
        } else {
            $query->where('created_at', '>=', $start->utc()->toDateTimeString())
                ->where('created_at', '<', $end->utc()->toDateTimeString());
        }
        $bookings = $query->orderBy('id')->limit(5001)
            ->get(['id', 'room_type_id', 'check_in', 'check_out', 'lifecycle_state', 'is_complimentary']);
        abort_if($bookings->count() > 5000, 422, 'Too many bookings; narrow the report dates.');

        foreach ($bookings->chunk(250) as $chunk) {
            $folios = DB::table('reservation_folios')->where('hotel_id', $hotelId)
                ->whereIn('reservation_record_id', $chunk->pluck('id')->all())
                ->get(['id', 'reservation_record_id', 'currency'])->keyBy('reservation_record_id');
            $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))
                ->where('hotel_id', $hotelId)->whereIn('folio_id', $folios->pluck('id')->all())
                ->where('entry_type', 'room_night');
            if ($byStay) $entries->whereBetween('stay_date', [$input['from'], $input['to']]);
            $charges = $entries->select('folio_id', 'stay_date')->selectRaw('SUM(amount_minor) as amount_minor')
                ->groupBy('folio_id', 'stay_date')->get()->groupBy('folio_id');

            foreach ($chunk as $booking) {
                // Do not silently lose a historical booking with a missing room type.
                $typeId = $booking->room_type_id;
                if (!isset($rows[$typeId])) {
                    $rows[$typeId] = ['roomTypeId' => (string) $typeId, 'roomTypeName' => 'Unknown room type',
                        'sold' => 0, 'available' => null, 'forecastNights' => 0,
                        'roomRevenueMinor' => 0, 'missingRateCount' => 0];
                }
                $arrival = CarbonImmutable::parse($booking->check_in, $zone)->startOfDay();
                $departure = CarbonImmutable::parse($booking->check_out, $zone)->startOfDay();
                $first = $byStay ? $arrival->max($start) : $arrival;
                $last = $byStay ? $departure->min($end) : $departure;
                $folio = $folios->get($booking->id);
                $rates = $folio === null ? collect() : $charges->get($folio->id, collect())->keyBy('stay_date');
                $row = &$rows[$typeId];
                for ($day = $first; $day->lt($last); $day = $day->addDay()) {
                    $date = $day->toDateString();
                    $forecast = $date >= $today;
                    if (($forecast && $booking->lifecycle_state === 'checked_out')
                        || (!$forecast && $booking->lifecycle_state === 'confirmed')) continue;
                    $row['sold']++;
                    if ($forecast) $row['forecastNights']++;
                    $rate = $rates->get($date);
                    if (($folio !== null && strtoupper($folio->currency) !== $currency)
                        || ($rate === null && !(bool) $booking->is_complimentary)) {
                        $row['missingRateCount']++;
                    } else {
                        $row['roomRevenueMinor'] += (int) ($rate?->amount_minor ?? 0);
                    }
                }
                unset($row);
            }
        }
        foreach ($rows as &$row) {
            if ($row['missingRateCount'] > 0) $row['roomRevenueMinor'] = null;
        }
        unset($row);
        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'currency' => $currency,
            'from' => $input['from'], 'to' => $input['to'], 'basis' => $input['basis'],
            'roomTypes' => array_values($rows),
            'scope' => 'operational_room_type_nights_and_active_folio_room_charges',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
