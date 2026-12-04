<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GuestStatisticsReportController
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
        $hotelId = (int) $hotel->id;
        $byStay = $input['basis'] === 'stay';
        $query = DB::table('reservation_records as b')
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->leftJoin('group_reservation_members as gm', fn ($j) => $j->on('gm.reservation_record_id', '=', 'b.id')->on('gm.hotel_id', '=', 'b.hotel_id'))
            ->where('b.hotel_id', $hotelId)->whereIn('b.lifecycle_state', ['confirmed', 'checked_in', 'checked_out']);
        if ($byStay) {
            $query->where('b.check_in', '<', $end->toDateString())->where('b.check_out', '>', $start->toDateString());
        } else {
            $query->where('b.created_at', '>=', $start->utc()->toDateTimeString())
                ->where('b.created_at', '<', $end->utc()->toDateTimeString());
        }
        $records = $query->orderBy('b.id')->limit(5001)->get([
            'b.id', 'b.reference', 'b.check_in', 'b.check_out', 'b.lifecycle_state',
            'gm.group_reservation_id', 'gm.position', 'g.id as guest_id', 'g.first_name', 'g.last_name', 'g.nationality',
        ]);
        abort_if($records->count() > 5000, 422, 'Too many room records; narrow the dates.');
        $groups = $records->groupBy(fn ($b) => $b->group_reservation_id === null
            ? 'room:'.$b->id : 'group:'.$b->group_reservation_id);
        $rows = []; $nationalities = []; $guestTotal = 0; $nightTotal = 0; $forecastTotal = 0;
        $missing = 0;
        foreach ($groups as $group) {
            $primary = $group->sortBy('position')->first();
            $guests = []; $stayNights = []; $states = []; $missingRooms = 0;
            foreach ($group as $record) {
                $arrival = CarbonImmutable::parse($record->check_in, $zone)->startOfDay();
                $departure = CarbonImmutable::parse($record->check_out, $zone)->startOfDay();
                $first = $byStay ? $arrival->max($start) : $arrival;
                $last = $byStay ? $departure->min($end) : $departure;
                // Avoid an unbounded loop for malformed or exceptionally long stays.
                abort_if($last->gt($first->addDays(3660)), 422, 'Stay exceeds supported reporting length.');
                if ($record->lifecycle_state === 'confirmed') {
                    $first = $first->max(CarbonImmutable::parse($today, $zone));
                } elseif ($record->lifecycle_state === 'checked_out') {
                    $last = $last->min(CarbonImmutable::parse($today, $zone));
                }
                if ($first->gte($last)) continue;
                $states[$record->lifecycle_state] = true;
                if ($record->guest_id === null) $missingRooms++;
                $key = (string) $record->guest_id;
                if ($record->guest_id !== null) {
                    $guests[$key] ??= ['name' => trim($record->first_name.' '.$record->last_name),
                        'nationality' => trim((string) $record->nationality), 'dates' => []];
                }
                for ($day = $first; $day->lt($last); $day = $day->addDay()) {
                    $date = $day->toDateString();
                    $stayNights[$date] = true;
                    if ($record->guest_id !== null) $guests[$key]['dates'][$date] = true;
                }
            }
            if ($stayNights === []) continue;
            $rowNights = 0; $rowForecast = 0; $labels = [];
            foreach ($guests as $guest) {
                $label = $guest['nationality'] !== '' ? $guest['nationality'] : null;
                $key = $label === null ? 'unknown' : 'nationality:'.mb_strtolower($label);
                $nationalities[$key] ??= ['nationality' => $label, 'guests' => 0, 'guestNights' => 0];
                $count = count($guest['dates']);
                $nationalities[$key]['guests']++;
                $nationalities[$key]['guestNights'] += $count;
                $rowNights += $count;
                $rowForecast += count(array_filter(array_keys($guest['dates']), fn ($date) => $date >= $today));
                if ($label !== null) $labels[$key] = $label;
                else $labels['unknown'] = 'Not recorded';
            }
            $guestTotal += count($guests); $nightTotal += $rowNights; $forecastTotal += $rowForecast;
            $missing += $missingRooms;
            $rows[] = [
                'bookingId' => (string) $primary->id, 'reference' => (string) $primary->reference,
                'guestName' => $primary->first_name === null ? null : trim($primary->first_name.' '.$primary->last_name),
                'checkIn' => (string) $group->min('check_in'), 'checkOut' => (string) $group->max('check_out'),
                'nights' => count($stayNights), 'guests' => count($guests), 'guestNights' => $rowNights,
                'forecastGuestNights' => $rowForecast, 'nationalities' => array_values($labels),
                'missingGuestRooms' => $missingRooms, 'status' => count($states) === 1 ? array_key_first($states) : 'mixed',
                'cityTaxMinor' => null,
            ];
        }
        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'from' => $input['from'], 'to' => $input['to'], 'basis' => $input['basis'],
            'summary' => ['guests' => $guestTotal, 'guestNights' => $nightTotal, 'forecastGuestNights' => $forecastTotal,
                'nationalities' => count(array_filter($nationalities, fn ($r) => $r['nationality'] !== null)),
                'stays' => count($rows), 'missingGuestRooms' => $missing, 'cityTaxMinor' => null],
            'nationalities' => array_values($nationalities), 'rows' => $rows,
            'scope' => 'registered_primary_guest_stays_current_records',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
