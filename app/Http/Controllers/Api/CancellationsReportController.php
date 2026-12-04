<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\FolioSettlementService;
use App\Domain\Reservations\NoShowRefundEligibility;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CancellationsReportController
{
    public function __invoke(Request $request, Hotel $hotel, FolioAccountingService $accounting, FolioSettlementService $settlement): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'basis' => ['required', 'in:arrival,booking'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        abort_unless($end->lte($start->addDays(93)), 422, 'Select up to 93 calendar days.');
        $hotelId = (int) $hotel->id;
        $currency = strtoupper($hotel->currency ?: 'PHP');
        $query = DB::table('reservation_records as b')
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->leftJoin('group_reservation_members as gm', fn ($j) => $j->on('gm.reservation_record_id', '=', 'b.id')->on('gm.hotel_id', '=', 'b.hotel_id'))
            ->where('b.hotel_id', $hotelId)
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show']);
        if ($input['basis'] === 'arrival') {
            $query->whereBetween('b.check_in', [$input['from'], $input['to']]);
        } else {
            $query->where('b.created_at', '>=', $start->utc()->toDateTimeString())
                ->where('b.created_at', '<', $end->utc()->toDateTimeString());
        }
        $records = $query->orderBy('b.id')->limit(5001)->get([
            'b.id', 'b.reference', 'b.check_in', 'b.check_out', 'b.created_at', 'b.lifecycle_state',
            'b.booking_source', 'b.is_complimentary', 'gm.group_reservation_id', 'gm.position',
            'g.first_name', 'g.last_name',
        ]);
        abort_if($records->count() > 5000, 422, 'Too many bookings; narrow the dates.');
        $groups = $records->groupBy(fn ($b) => $b->group_reservation_id === null
            ? 'room:'.$b->id : 'group:'.$b->group_reservation_id);
        $failed = $records->filter(fn ($b) => in_array($b->lifecycle_state, ['cancelled', 'no_show'], true));
        abort_if($failed->count() > 1000, 422, 'Too many cancellation records; narrow the dates.');
        $folios = DB::table('reservation_folios')->where('hotel_id', $hotelId)
            ->whereIntegerInRaw('reservation_record_id', $failed->pluck('id')->all())->get()->keyBy('reservation_record_id');
        $events = DB::table('reservation_booking_events')->where('hotel_id', $hotelId)
            ->whereIntegerInRaw('reservation_record_id', $failed->pluck('id')->all())
            ->whereIn('new_state', ['cancelled', 'no_show'])->where('old_state', 'confirmed')
            ->orderByDesc('id')->get(['reservation_record_id', 'event_type', 'new_state', 'created_at'])->groupBy('reservation_record_id');
        $summaries = collect();
        foreach ($folios->values()->chunk(200) as $batch) {
            $summaries = $summaries->union($accounting->summariesForHotel($hotelId, $batch));
        }

        $rows = [];
        $cancelled = 0; $noShows = 0; $mixed = 0;
        $affectedNights = 0; $unknown = 0; $knownLoss = 0;
        $localDate = fn ($date) => $date === null ? null : CarbonImmutable::parse($date, 'UTC')->setTimezone($zone)->toDateString();
        foreach ($groups as $group) {
            $affected = $group->filter(fn ($b) => in_array($b->lifecycle_state, ['cancelled', 'no_show'], true));
            if ($affected->isEmpty()) continue;
            $primary = $group->sortBy('position')->first();
            $states = $group->pluck('lifecycle_state')->unique();
            $state = $states->count() === 1 ? $states->first() : 'mixed';
            if ($state === 'cancelled') $cancelled++;
            elseif ($state === 'no_show') $noShows++;
            else $mixed++;

            $nights = 0; $gross = 0; $fee = 0; $kept = 0; $loss = 0;
            $grossKnown = true; $feeKnown = true; $keptKnown = true;
            $eventDates = []; $outcomes = [];
            foreach ($affected as $booking) {
                $nights += (int) max(0, CarbonImmutable::parse($booking->check_in)->diffInDays(CarbonImmutable::parse($booking->check_out), false));
                $event = $events->get($booking->id, collect())->firstWhere('new_state', $booking->lifecycle_state);
                if ($event !== null) $eventDates[] = $localDate($event->created_at);
                $folio = $folios->get($booking->id);
                $s = $folio === null ? null : $summaries->get($folio->id);
                if ($s === null || strtoupper($folio->currency) !== $currency) {
                    $grossKnown = $feeKnown = $keptKnown = false;
                    $outcomes[] = 'Missing priced folio or currency mismatch';
                    continue;
                }
                $value = (int) $s['roomSubtotalMinor'];
                $gross += $value;
                $effectiveFee = null;
                $allocated = null;
                if ($booking->lifecycle_state === 'no_show') {
                    $clearance = NoShowRefundEligibility::clearance($hotelId, (int) $booking->id, (int) $folio->id);
                    if ($clearance !== null && (int) $clearance->gross_minor === (int) $s['netRecordedChargesMinor']) {
                        $effectiveFee = (int) $clearance->gross_minor;
                        $statement = $settlement->statement($hotel, (int) $booking->id);
                        $allocated = min($effectiveFee, max(0, (int) $statement['verifiedAllocatedMinor']));
                        $outcomes[] = 'Reviewed no-show fee';
                    }
                } elseif (in_array($event?->event_type, ['cancelled_priced_unpaid', 'cancelled_gateway_refunded'], true)
                    && (int) $s['netRecordedChargesMinor'] === 0
                    && (int) $s['staffConfirmedPaymentsMinor'] === 0
                    && (int) $s['pendingReviewPaymentsMinor'] === 0) {
                    $effectiveFee = 0;
                    $allocated = 0;
                    $outcomes[] = 'Recorded full charge waiver';
                }
                if ($effectiveFee === null) {
                    $feeKnown = $keptKnown = false;
                    $outcomes[] = 'Policy outcome not recorded or unresolved';
                } else {
                    $fee += $effectiveFee;
                    $loss += max(0, $value - $effectiveFee);
                    if ($allocated === null) $keptKnown = false;
                    else $kept += $allocated;
                }
            }
            $affectedNights += $nights;
            if (!$grossKnown || !$feeKnown) $unknown++;
            else $knownLoss += $loss;
            $sources = $affected->map(fn ($b) => $b->booking_source ?: 'unknown')->unique();
            $rows[] = [
                'bookingId' => (string) $primary->id, 'reference' => (string) $primary->reference,
                'guestName' => $primary->first_name === null ? null : trim($primary->first_name.' '.$primary->last_name),
                'checkIn' => (string) $affected->min('check_in'), 'checkOut' => (string) $affected->max('check_out'),
                'nights' => $nights, 'source' => $sources->count() === 1 ? (string) $sources->first() : 'mixed',
                'status' => $state, 'bookedDate' => $localDate($primary->created_at),
                'cancelledDate' => count($eventDates) === $affected->count() ? max($eventDates) : null,
                'bookingValueMinor' => $grossKnown ? $gross : null,
                'feeMinor' => $feeKnown ? $fee : null,
                'lostMinor' => $grossKnown && $feeKnown ? $loss : null,
                'keptMinor' => $keptKnown ? $kept : null,
                'policyOutcome' => implode('; ', array_unique($outcomes)),
            ];
        }
        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'currency' => $currency, 'from' => $input['from'], 'to' => $input['to'], 'basis' => $input['basis'],
            'summary' => ['bookings' => $groups->count(), 'cancelled' => $cancelled, 'noShows' => $noShows,
                'mixed' => $mixed, 'affectedNights' => $affectedNights, 'unresolved' => $unknown,
                'lostMinor' => $unknown === 0 ? $knownLoss : null, 'knownLostMinor' => $knownLoss],
            'rows' => $rows, 'scope' => 'recorded_policy_outcomes_not_realized_revenue_loss',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
