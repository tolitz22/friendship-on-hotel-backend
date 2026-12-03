<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ActiveFolioChargeReader;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BookingChannelAnalyticsController
{
    private const CHANNELS = ['direct', 'walk_in', 'website', 'ota', 'other', 'unknown'];

    private static function channel(?string $source): string
    {
        return match ($source) {
            'direct', 'phone', 'email', 'facebook' => 'direct',
            'walk_in' => 'walk_in',
            'website' => 'website',
            'agoda', 'booking_com', 'airbnb' => 'ota',
            'other' => 'other',
            default => 'unknown',
        };
    }

    private static function percent(int $n, int $d): ?float
    {
        return $d > 0 ? round(100 * $n / $d, 2) : null;
    }

    public function __invoke(Request $request, Hotel $hotel, ActiveFolioChargeReader $charges): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        if ($end->gt($start->addDays(366))) {
            throw ValidationException::withMessages(['to' => ['Select at most 366 calendar days.']]);
        }
        $from = $start->utc()->toDateTimeString();
        $until = $end->utc()->toDateTimeString();
        $currency = strtoupper($hotel->currency ?: 'PHP');
        $rows = [];
        foreach (self::CHANNELS as $key) {
            $rows[$key] = ['channel' => $key, 'bookings' => 0, 'cancelled' => 0, 'noShows' => 0,
                'eligibleForValue' => 0, 'pricedBookings' => 0, 'bookingValueMinor' => 0,
                'postedRoomRevenueMinor' => 0];
        }

        $cohort = DB::table('reservation_records as r')->where('r.hotel_id', $hotel->id)
            ->where('r.created_at', '>=', $from)->where('r.created_at', '<', $until);
        $sources = [];
        foreach ((clone $cohort)->select('r.booking_source', 'r.lifecycle_state')
            ->selectRaw('COUNT(*) as total')->groupBy('r.booking_source', 'r.lifecycle_state')->get() as $record) {
            $key = self::channel($record->booking_source);
            $n = (int) $record->total;
            $source = $record->booking_source ?: 'unknown';
            $sources[$source] ??= ['source' => $source, 'channel' => $key, 'bookings' => 0, 'cancelled' => 0];
            $sources[$source]['bookings'] += $n;
            $rows[$key]['bookings'] += $n;
            if ($record->lifecycle_state === 'cancelled') {
                $rows[$key]['cancelled'] += $n;
                $sources[$source]['cancelled'] += $n;
            }
            if ($record->lifecycle_state === 'no_show') $rows[$key]['noShows'] += $n;
            if (in_array($record->lifecycle_state, ['confirmed', 'checked_in', 'checked_out'], true)) {
                $rows[$key]['eligibleForValue'] += $n;
            }
        }

        // Effective folio charge totals (not earned revenue or collected cash).
        // The shared reader handles materialized and historical pricing revisions.
        (clone $cohort)->whereIn('r.lifecycle_state', ['confirmed', 'checked_in', 'checked_out'])
            ->join('reservation_folios as f', function ($join): void {
                $join->on('f.reservation_record_id', '=', 'r.id')->on('f.hotel_id', '=', 'r.hotel_id');
            })->where('f.currency', $currency)
            ->select('r.id as booking_id', 'r.booking_source', 'f.id', 'f.hotel_id', 'f.reservation_record_id')
            ->chunkById(250, function ($folios) use (&$rows, $charges, $hotel): void {
                $base = $charges->unrevisedAmountsByFolio((int) $hotel->id, $folios->pluck('id')->all());
                foreach ($folios as $folio) {
                    $amounts = $base->get($folio->id) ?? $charges->amounts($folio);
                    if ($amounts->isEmpty()) continue;
                    $key = self::channel($folio->booking_source);
                    $rows[$key]['pricedBookings']++;
                    $rows[$key]['bookingValueMinor'] += (int) $amounts->sum('amount_minor');
                }
            }, 'r.id', 'booking_id');

        // Same ROOM_REV source types as the financial reconciliation report.
        // Recognition and reversal use the original deferred journal link;
        // reviewed tax corrections use their explicit assessment link.
        $revenue = DB::table('financial_posting_journals as j')
            ->join('financial_posting_lines as l', 'l.journal_id', '=', 'j.id')
            ->leftJoin('financial_room_revenue_recognitions as n', function ($join): void {
                $join->on('n.hotel_id', '=', 'j.hotel_id')
                    ->on('n.recognition_journal_id', '=', DB::raw('COALESCE(j.reverses_journal_id, j.id)'));
            })->leftJoin('financial_folio_night_assessments as a', function ($join): void {
                $join->on('a.hotel_id', '=', 'j.hotel_id')->on('a.source_journal_id', '=', 'n.source_journal_id');
            })->leftJoin('financial_folio_night_corrections as c', function ($join): void {
                $join->on('c.hotel_id', '=', 'j.hotel_id')->on('c.journal_id', '=', 'j.id');
            })->leftJoin('financial_folio_night_assessments as ca', function ($join): void {
                $join->on('ca.hotel_id', '=', 'j.hotel_id')->on('ca.id', '=', 'c.assessment_id');
            })->leftJoin('reservation_records as r', function ($join): void {
                $join->on('r.hotel_id', '=', 'j.hotel_id')
                    ->on('r.id', '=', DB::raw('COALESCE(ca.reservation_record_id, a.reservation_record_id)'));
            })
            ->where('j.hotel_id', $hotel->id)->whereBetween('j.business_date', [$input['from'], $input['to']])
            ->whereIn('j.source_type', ['nightly_revenue', 'nightly_revenue_reversal', 'folio_tax_correction'])
            ->where('l.account_code', 'ROOM_REV')
            ->select('r.booking_source', 'j.currency')
            ->selectRaw('SUM(l.credit_minor) as credits, SUM(l.debit_minor) as debits')
            ->groupBy('r.booking_source', 'j.currency')->get();
        $revenueAvailable = !$revenue->contains(fn ($row) => $row->currency !== $currency);
        $unattributed = 0;
        if ($revenueAvailable) {
            foreach ($revenue as $row) {
                $amount = (int) $row->credits - (int) $row->debits;
                if ($row->booking_source === null) {
                    $unattributed += $amount;
                } else {
                    $rows[self::channel($row->booking_source)]['postedRoomRevenueMinor'] += $amount;
                }
            }
        }
        $totalRevenue = $revenueAvailable ? array_sum(array_column($rows, 'postedRoomRevenueMinor')) + $unattributed : null;
        foreach ($rows as &$row) {
            $row['cancellationRate'] = self::percent($row['cancelled'], $row['bookings']);
            $row['averageBookingValueMinor'] = $row['pricedBookings'] > 0
                ? (int) round($row['bookingValueMinor'] / $row['pricedBookings']) : null;
            $row['revenueShare'] = $revenueAvailable
                ? self::percent($row['postedRoomRevenueMinor'], $totalRevenue) : null;
            if (!$revenueAvailable) $row['postedRoomRevenueMinor'] = null;
        }
        unset($row);
        foreach ($sources as &$source) {
            $source['cancellationRate'] = self::percent($source['cancelled'], $source['bookings']);
        }
        unset($source);

        // Complimentary amounts are whole-booking waived values, not revenue.
        // Use arrival cohorts for value and clipped stay dates for booked nights.
        $comp = DB::table('reservation_records as r')
            ->leftJoin('reservation_folios as f', function ($join): void {
                $join->on('f.reservation_record_id', '=', 'r.id')->on('f.hotel_id', '=', 'r.hotel_id');
            })->where('r.hotel_id', $hotel->id)->where('r.is_complimentary', true)
            ->whereIn('r.lifecycle_state', ['confirmed', 'checked_in', 'checked_out'])
            ->where('r.check_in', '<', $end->toDateString())->where('r.check_out', '>', $start->toDateString());
        $complimentary = ['roomReservations' => 0, 'bookedRoomNights' => 0,
            'checkedOutScheduledRoomNights' => 0, 'arrivalRoomReservations' => 0,
            'arrivalCohortWaivedValueMinor' => 0, 'arrivalCohortMissingValueCount' => 0];
        (clone $comp)->select('r.id', 'r.check_in', 'r.check_out', 'r.lifecycle_state',
            'r.complimentary_room_value_minor', 'f.currency')
            ->chunkById(250, function ($records) use (&$complimentary, $start, $end, $currency): void {
                foreach ($records as $record) {
                    $arrival = CarbonImmutable::parse($record->check_in, $start->timezone)->startOfDay();
                    $departure = CarbonImmutable::parse($record->check_out, $start->timezone)->startOfDay();
                    $nights = (int) max(0, $arrival->max($start)->diffInDays($departure->min($end), false));
                    $complimentary['roomReservations']++;
                    $complimentary['bookedRoomNights'] += $nights;
                    if ($record->lifecycle_state === 'checked_out') {
                        $complimentary['checkedOutScheduledRoomNights'] += $nights;
                    }
                    if ($arrival->gte($start) && $arrival->lt($end)) {
                        $complimentary['arrivalRoomReservations']++;
                        if ($record->currency !== $currency || $record->complimentary_room_value_minor === null) {
                            $complimentary['arrivalCohortMissingValueCount']++;
                        } else {
                            $complimentary['arrivalCohortWaivedValueMinor'] += (int) $record->complimentary_room_value_minor;
                        }
                    }
                }
            }, 'r.id', 'id');
        if ($complimentary['arrivalCohortMissingValueCount'] > 0) {
            $complimentary['arrivalCohortWaivedValueMinor'] = null;
        }

        // Checkout-start cohort, not unique website visitors. Public holds are
        // deduplicated by the existing checkout idempotency constraints.
        $holds = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $started = (int) $holds->sum();
        $converted = (int) ($holds['converted'] ?? 0);

        return response()->json(['data' => [
            'hotelId' => (string) $hotel->id, 'from' => $input['from'], 'to' => $input['to'],
            'currency' => $currency, 'complimentary' => $complimentary, 'channels' => array_values($rows), 'sources' => array_values($sources),
            'postedRoomRevenueMinor' => $totalRevenue,
            'unattributedRevenueMinor' => $revenueAvailable ? $unattributed : null,
            'website' => ['checkoutStarts' => $started, 'confirmedCheckouts' => $converted,
                'checkoutConversionRate' => self::percent($converted, $started), 'visitorConversionRate' => null],
        ], 'meta' => [
            'bookingDateBasis' => 'hotel_local_created_at_current_status',
            'revenueDateBasis' => 'posting_business_date_unreconciled',
            'bookingValueBasis' => 'effective_folio_charges_priced_confirmed_and_stayed_bookings',
            'complimentaryNightBasis' => 'scheduled_stay_overlap_current_status_not_physical_occupancy',
            'complimentaryValueBasis' => 'whole_stay_waived_value_arrival_cohort_not_earned_revenue',
            'conversionDateBasis' => 'hotel_local_hold_created_at_current_status',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
