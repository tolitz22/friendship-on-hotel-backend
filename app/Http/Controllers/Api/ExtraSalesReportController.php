<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ExtraSalesReportController
{
    private const CATEGORIES = ['Extra service', 'Food and drinks', 'Minibar', 'Laundry', 'Extra person', 'Other incidental'];

    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'basis' => ['required', 'in:sale,delivery'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        abort_unless($end->lte($start->addDays(93)), 422, 'Select up to 93 calendar days.');
        $hotelId = (int) $hotel->id;
        $available = Schema::hasColumn('folio_adjustments', 'is_routine_incidental');
        $base = [
            'hotelId' => (string) $hotelId, 'from' => $input['from'], 'to' => $input['to'],
            'basis' => $input['basis'], 'timezone' => $zone,
            'scope' => 'gross_recorded_incidental_charges',
        ];
        // No delivery timestamp is captured by the current incidental workflow.
        // A sale date must never be silently substituted for a delivery date.
        if ($input['basis'] === 'delivery' || !$available) {
            return response()->json(['data' => $base + [
                'available' => false,
                'reason' => $input['basis'] === 'delivery' ? 'delivery_not_recorded' : 'classification_unavailable',
                'rows' => [], 'totals' => [],
            ]])->header('Cache-Control', 'private, no-store');
        }
        $records = DB::table('folio_adjustments as a')
            ->join('reservation_folios as f', fn ($j) => $j->on('f.id', '=', 'a.folio_id')->on('f.hotel_id', '=', 'a.hotel_id'))
            ->join('reservation_records as b', fn ($j) => $j->on('b.id', '=', 'f.reservation_record_id')->on('b.hotel_id', '=', 'f.hotel_id'))
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->leftJoin('rooms as r', fn ($j) => $j->on('r.id', '=', 'b.assigned_room_id')->on('r.hotel_id', '=', 'b.hotel_id'))
            ->where('a.hotel_id', $hotelId)->where('a.is_routine_incidental', true)->where('a.kind', 'debit')
            ->where('a.created_at', '>=', $start->utc()->toDateTimeString())
            ->where('a.created_at', '<', $end->utc()->toDateTimeString())
            ->orderByDesc('a.created_at')->orderByDesc('a.id')->limit(5001)
            ->get(['a.id', 'a.reason', 'a.amount_minor', 'a.created_at', 'f.currency',
                'b.id as booking_id', 'b.reference', 'b.lifecycle_state', 'g.first_name', 'g.last_name', 'r.number']);
        abort_if($records->count() > 5000, 422, 'Too many extra charges; narrow the reporting dates.');
        $totals = [];
        $rows = [];
        foreach ($records as $record) {
            $parts = explode(': ', (string) $record->reason, 2);
            $classified = count($parts) === 2 && in_array($parts[0], self::CATEGORIES, true);
            $category = $classified ? $parts[0] : 'Unclassified';
            $currency = strtoupper((string) $record->currency);
            $amount = (int) $record->amount_minor;
            $totals[$currency] ??= ['currency' => $currency, 'charges' => 0, 'amountMinor' => 0];
            $totals[$currency]['charges']++;
            $totals[$currency]['amountMinor'] += $amount;
            $rows[] = [
                'id' => (string) $record->id, 'bookingId' => (string) $record->booking_id,
                'reference' => (string) $record->reference,
                'guestName' => $record->first_name === null ? null : trim($record->first_name.' '.$record->last_name),
                'roomNumber' => $record->number === null ? null : (string) $record->number,
                'bookingStatus' => (string) $record->lifecycle_state,
                'category' => $category, 'description' => $classified ? $parts[1] : (string) $record->reason,
                'soldAt' => CarbonImmutable::parse($record->created_at, 'UTC')->toIso8601String(),
                'deliveryDate' => null, 'currency' => $currency, 'amountMinor' => $amount,
            ];
        }
        return response()->json(['data' => $base + [
            'available' => true, 'reason' => null, 'rows' => $rows, 'totals' => array_values($totals),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
