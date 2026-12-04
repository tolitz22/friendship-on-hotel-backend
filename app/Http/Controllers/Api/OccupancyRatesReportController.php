<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OccupancyRatesReportController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::parse($input['from']);
        $to = CarbonImmutable::parse($input['to']);
        abort_unless($from->diffInDays($to) <= 92, 422, 'Select up to 93 nights.');
        $today = CarbonImmutable::today($hotel->timezone ?: 'Asia/Manila')->toDateString();
        $hotelId = $hotel->id;

        $rooms = DB::table('rooms')->where('hotel_id', $hotelId)->pluck('id');
        $bookings = DB::table('reservation_records')
            ->where('hotel_id', $hotelId)
            ->whereIn('lifecycle_state', ['confirmed', 'checked_in', 'checked_out'])
            ->where('check_in', '<=', $input['to'])->where('check_out', '>', $input['from'])
            ->get(['id', 'check_in', 'check_out', 'lifecycle_state', 'is_complimentary']);

        $blocks = DB::table('room_inventory_blocks')->where('hotel_id', $hotelId)
            ->whereIn('room_id', $rooms)->where('is_active', true)
            ->where('check_in', '<=', $input['to'])->where('check_out', '>', $input['from'])
            ->get(['room_id', 'check_in', 'check_out']);

        // Accommodation charges only, not extras, deposits or payment receipts.
        // Use the same active pricing-revision scope as the folio nightly view.
        $charges = ActiveFolioEntryScope::apply(DB::table('folio_entries as e'), 'e')
            ->join('reservation_folios as f', function ($join): void {
                $join->on('f.id', '=', 'e.folio_id')->on('f.hotel_id', '=', 'e.hotel_id');
            })
            ->join('reservation_records as b', function ($join): void {
                $join->on('b.id', '=', 'f.reservation_record_id')->on('b.hotel_id', '=', 'f.hotel_id');
            })
            ->where('e.hotel_id', $hotelId)
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in', 'checked_out'])
            ->where('e.entry_type', 'room_night')
            ->whereBetween('e.stay_date', [$input['from'], $input['to']])
            ->select('f.reservation_record_id', 'e.stay_date')
            ->selectRaw('SUM(e.amount_minor) as amount_minor')
            ->groupBy('f.reservation_record_id', 'e.stay_date')->get()
            ->groupBy('stay_date');

        $nights = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $forecast = $date >= $today;
            $eligible = $bookings->filter(fn ($b): bool =>
                $b->check_in <= $date && $date < $b->check_out
                && ($forecast ? $b->lifecycle_state !== 'checked_out' : $b->lifecycle_state !== 'confirmed'));
            $sold = $eligible->count();
            $blocked = $blocks->filter(fn ($b): bool =>
                $b->check_in <= $date && $date < $b->check_out)->pluck('room_id')->unique()->count();
            $capacity = max(0, $rooms->count() - $blocked);
            $byBooking = $charges->get($date, collect())->keyBy('reservation_record_id');
            $revenue = 0;
            $missing = 0;
            foreach ($eligible as $booking) {
                $charge = $byBooking->get($booking->id);
                if ($charge === null && !(bool) $booking->is_complimentary) {
                    $missing++;
                } else {
                    $revenue += (int) ($charge?->amount_minor ?? 0);
                }
            }
            $nights[] = [
                'date' => $date, 'forecast' => $forecast, 'sold' => $sold,
                'blocked' => $blocked, 'capacity' => $capacity,
                'roomRevenueMinor' => $missing === 0 ? $revenue : null,
                'missingRateCount' => $missing,
            ];
        }

        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'currency' => (string) ($hotel->currency ?: 'PHP'),
            'from' => $input['from'], 'to' => $input['to'],
            'nights' => $nights,
            'scope' => 'operational_booking_nights_current_inventory_and_active_folio_room_charges',
        ]]);
    }
}
