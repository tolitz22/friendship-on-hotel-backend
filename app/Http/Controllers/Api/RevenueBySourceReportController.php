<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RevenueBySourceReportController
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
        $currency = strtoupper($hotel->currency ?: 'PHP');
        $hotelId = $hotel->id;
        $byStay = $input['basis'] === 'stay';
        $utcFrom = $start->utc()->toDateTimeString();
        $utcUntil = $end->utc()->toDateTimeString();

        $eligible = DB::table('reservation_records as b')->where('b.hotel_id', $hotelId)
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in', 'checked_out']);
        $cohort = clone $eligible;
        if ($byStay) {
            $cohort->where('b.check_in', '<', $end->toDateString())
                ->where('b.check_out', '>', $start->toDateString());
        } else {
            $cohort->where('b.created_at', '>=', $utcFrom)->where('b.created_at', '<', $utcUntil);
        }
        $bookings = $cohort->orderBy('b.id')->limit(5001)
            ->get(['b.id', 'b.booking_source', 'b.lifecycle_state', 'b.check_in', 'b.check_out', 'b.is_complimentary']);
        abort_if($bookings->count() > 5000, 422, 'Too many bookings; narrow the reporting dates.');

        $rows = [];
        $allBookings = [];
        $rowFor = static function (?string $source) use (&$rows): string {
            $key = trim((string) $source) ?: 'unknown';
            $rows[$key] ??= ['source' => $key, 'bookingKeys' => [], 'unitNights' => 0,
                'forecastNights' => 0, 'roomRevenueMinor' => 0, 'extrasRevenueMinor' => 0, 'missingRateCount' => 0];
            return $key;
        };

        foreach ($bookings->chunk(250) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $groups = DB::table('group_reservation_members')->where('hotel_id', $hotelId)
                ->whereIn('reservation_record_id', $ids)->pluck('group_reservation_id', 'reservation_record_id');
            $folios = DB::table('reservation_folios')->where('hotel_id', $hotelId)
                ->whereIn('reservation_record_id', $ids)->get(['id', 'reservation_record_id', 'currency'])
                ->keyBy('reservation_record_id');
            $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))
                ->where('hotel_id', $hotelId)->whereIn('folio_id', $folios->pluck('id')->all())
                ->where('entry_type', 'room_night');
            if ($byStay) {
                $entries->whereBetween('stay_date', [$input['from'], $input['to']]);
            }
            $charges = $entries->select('folio_id', 'stay_date')->selectRaw('SUM(amount_minor) as amount_minor')
                ->groupBy('folio_id', 'stay_date')->get()->groupBy('folio_id');

            foreach ($chunk as $booking) {
                $arrival = CarbonImmutable::parse($booking->check_in, $zone)->startOfDay();
                $departure = CarbonImmutable::parse($booking->check_out, $zone)->startOfDay();
                $first = $byStay ? $arrival->max($start) : $arrival;
                $last = $byStay ? $departure->min($end) : $departure;
                $folio = $folios->get($booking->id);
                $rates = $folio === null ? collect() : $charges->get($folio->id, collect())->keyBy('stay_date');
                $group = $groups->get($booking->id);
                $bookingKey = $group === null ? 'room:'.$booking->id : 'group:'.$group;
                for ($day = $first; $day->lt($last); $day = $day->addDay()) {
                    $date = $day->toDateString();
                    $forecast = $date >= $today;
                    if (($forecast && $booking->lifecycle_state === 'checked_out')
                        || (!$forecast && $booking->lifecycle_state === 'confirmed')) continue;
                    $key = $rowFor($booking->booking_source);
                    $row = &$rows[$key];
                    $row['bookingKeys'][$bookingKey] = true;
                    $allBookings[$bookingKey] = true;
                    $row['unitNights']++;
                    if ($forecast) $row['forecastNights']++;
                    $rate = $rates->get($date);
                    if (($folio !== null && strtoupper($folio->currency) !== $currency)
                        || ($rate === null && !(bool) $booking->is_complimentary)) {
                        $row['missingRateCount']++;
                    } else {
                        $row['roomRevenueMinor'] += (int) ($rate?->amount_minor ?? 0);
                    }
                    unset($row);
                }
            }
        }

        // The dedicated incidental route records creation time, not service
        // delivery time. Never classify generic debits, deposits or payments as extras.
        $extrasAvailable = Schema::hasColumn('folio_adjustments', 'is_routine_incidental');
        if ($extrasAvailable) {
            $extras = (clone $eligible)
                ->join('reservation_folios as f', function ($join): void {
                    $join->on('f.reservation_record_id', '=', 'b.id')->on('f.hotel_id', '=', 'b.hotel_id');
                })->join('folio_adjustments as a', function ($join): void {
                    $join->on('a.folio_id', '=', 'f.id')->on('a.hotel_id', '=', 'f.hotel_id');
                })->where('a.is_routine_incidental', true)->where('a.kind', 'debit');
            $dateColumn = $byStay ? 'a.created_at' : 'b.created_at';
            foreach ($extras->where($dateColumn, '>=', $utcFrom)->where($dateColumn, '<', $utcUntil)
                ->select('b.booking_source', 'f.currency')->selectRaw('SUM(a.amount_minor) as amount_minor')
                ->groupBy('b.booking_source', 'f.currency')->get() as $extra) {
                $key = $rowFor($extra->booking_source);
                if (strtoupper($extra->currency) !== $currency) {
                    $rows[$key]['extrasRevenueMinor'] = null;
                } elseif ($rows[$key]['extrasRevenueMinor'] !== null) {
                    $rows[$key]['extrasRevenueMinor'] += (int) $extra->amount_minor;
                }
            }
        }

        foreach ($rows as &$row) {
            $row['bookings'] = count($row['bookingKeys']);
            unset($row['bookingKeys']);
            if ($row['missingRateCount'] > 0) $row['roomRevenueMinor'] = null;
            if (!$extrasAvailable) $row['extrasRevenueMinor'] = null;
        }
        unset($row);
        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'currency' => $currency,
            'from' => $input['from'], 'to' => $input['to'], 'basis' => $input['basis'],
            'bookings' => count($allBookings), 'sources' => array_values($rows), 'extrasAvailable' => $extrasAvailable,
            'scope' => 'operational_accommodation_and_recorded_incidental_charges',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
