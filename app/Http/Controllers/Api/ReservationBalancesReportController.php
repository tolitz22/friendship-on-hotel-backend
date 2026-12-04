<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReservationBalancesReportController
{
    public function __invoke(Request $request, Hotel $hotel, FolioAccountingService $accounting): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'basis' => ['required', 'in:stay,booking'],
            'open_only' => ['sometimes', 'boolean'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        abort_unless($end->lte($start->addDays(93)), 422, 'Select up to 93 calendar days.');
        $allOpen = $request->boolean('open_only');
        $hotelId = (int) $hotel->id;
        $currency = strtoupper($hotel->currency ?: 'PHP');

        // Select matching room records, then expand their entire booking account.
        // The open-balances view deliberately ignores the date filter.
        $matched = DB::table('reservation_records')->where('hotel_id', $hotelId);
        if (!$allOpen) {
            if ($input['basis'] === 'stay') {
                $matched->where('check_in', '<', $end->toDateString())->where('check_out', '>', $start->toDateString());
            } else {
                $matched->where('created_at', '>=', $start->utc()->toDateTimeString())
                    ->where('created_at', '<', $end->utc()->toDateTimeString());
            }
        }
        $ids = $matched->orderBy('id')->limit(5001)->pluck('id');
        abort_if($ids->count() > 5000, 422, 'Too many room records for this report.');
        $groupIds = DB::table('group_reservation_members')->where('hotel_id', $hotelId)
            ->whereIntegerInRaw('reservation_record_id', $ids->all())->pluck('group_reservation_id')->unique();
        $members = DB::table('group_reservation_members')->where('hotel_id', $hotelId)
            ->whereIntegerInRaw('group_reservation_id', $groupIds->all())->orderBy('position')->orderBy('reservation_record_id')
            ->limit(5001)->get(['group_reservation_id', 'reservation_record_id', 'position']);
        $ids = $ids->merge($members->pluck('reservation_record_id'))->unique()->values();
        abort_if($members->count() > 5000 || $ids->count() > 5000, 422, 'Too many linked room records for this report.');
        $links = $members->keyBy('reservation_record_id');
        $records = DB::table('reservation_records as b')
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->leftJoin('rooms as r', fn ($j) => $j->on('r.id', '=', 'b.assigned_room_id')->on('r.hotel_id', '=', 'b.hotel_id'))
            ->where('b.hotel_id', $hotelId)->whereIntegerInRaw('b.id', $ids->all())
            ->get(['b.id', 'b.reference', 'b.lifecycle_state', 'b.check_in', 'b.check_out', 'g.first_name', 'g.last_name', 'r.number']);
        $accounts = $records->groupBy(fn ($b) => $links->has($b->id)
            ? 'group:'.$links->get($b->id)->group_reservation_id : 'room:'.$b->id);
        $folios = DB::table('reservation_folios')->where('hotel_id', $hotelId)
            ->whereIntegerInRaw('reservation_record_id', $ids->all())->get()->keyBy('reservation_record_id');
        $summaries = collect();
        $extras = collect();
        $refunds = collect();
        $extrasAvailable = Schema::hasColumn('folio_adjustments', 'is_routine_incidental');
        $refundCoverage = Schema::hasTable('folio_refund_requests') && Schema::hasTable('folio_refund_disbursement_evidence');
        foreach ($folios->values()->chunk(200) as $batch) {
            $summaries = $summaries->union($accounting->summariesForHotel($hotelId, $batch));
            $folioIds = $batch->pluck('id')->all();
            if ($extrasAvailable) {
                $extras = $extras->union(DB::table('folio_adjustments')->where('hotel_id', $hotelId)
                    ->whereIn('folio_id', $folioIds)->where('is_routine_incidental', true)->where('kind', 'debit')
                    ->groupBy('folio_id')->selectRaw('folio_id, SUM(amount_minor) as amount')->pluck('amount', 'folio_id'));
            }
            if ($refundCoverage) {
                // Gateway principal is already deducted by the shared accounting reader.
                // Count other verified refunds once, excluding gateway-linked requests.
                $q = DB::table('folio_refund_requests as r')->where('r.hotel_id', $hotelId)
                    ->whereIn('r.folio_id', $folioIds)->where('r.status', 'approved')
                    ->whereExists(fn ($d) => $d->selectRaw('1')->from('folio_refund_disbursement_evidence as d')
                        ->whereColumn('d.hotel_id', 'r.hotel_id')->whereColumn('d.refund_request_id', 'r.id')->where('d.status', 'verified'));
                if (Schema::hasTable('live_booking_refund_links')) {
                    $q->whereNotExists(fn ($l) => $l->selectRaw('1')->from('live_booking_refund_links as l')
                        ->whereColumn('l.hotel_id', 'r.hotel_id')->whereColumn('l.refund_request_id', 'r.id'));
                }
                $refunds = $refunds->union($q->groupBy('r.folio_id')->selectRaw('r.folio_id, SUM(r.amount_minor) as amount')->pluck('amount', 'folio_id'));
            }
        }

        $rows = [];
        $summary = ['inHouseMinor' => 0, 'afterCheckoutMinor' => 0, 'advanceMinor' => 0,
            'outstandingMinor' => 0, 'unpaid' => 0, 'partPaid' => 0, 'incomplete' => 0];
        foreach ($accounts as $key => $stays) {
            $stays = $stays->sortBy(fn ($b) => $links->get($b->id)?->position ?? 1)->values();
            $primary = $stays->first();
            $states = $stays->pluck('lifecycle_state')->unique();
            $status = $states->count() === 1 ? (string) $states->first() : 'requires_review';
            $complete = $refundCoverage;
            if (str_starts_with($key, 'group:')) {
                $groupId = $links->get($primary->id)->group_reservation_id;
                $complete = $complete && $members->where('group_reservation_id', $groupId)->count() === $stays->count();
            }
            $room = 0; $extra = 0; $adjustment = 0; $total = 0; $paid = 0; $balance = 0;
            $inHouse = 0; $after = 0; $advance = 0; $pending = 0; $credit = 0;
            foreach ($stays as $stay) {
                $folio = $folios->get($stay->id);
                if ($folio === null || strtoupper($folio->currency) !== $currency || !$summaries->has($folio->id)) {
                    $complete = false;
                    continue;
                }
                $s = $summaries->get($folio->id);
                $amount = (int) $s['netRecordedChargesMinor'];
                $received = (int) $s['staffConfirmedPaymentsMinor'] - (int) $refunds->get($folio->id, 0);
                if ($received < 0) $complete = false;
                $due = max(0, $amount - $received);
                $room += (int) $s['roomSubtotalMinor'];
                $incidental = (int) $extras->get($folio->id, 0);
                $extra += $incidental;
                $adjustment += (int) $s['additionalDebitsMinor'] - $incidental - (int) $s['creditsMinor'];
                $total += $amount;
                $paid += $received;
                $pending += (int) $s['pendingReviewPaymentsMinor'];
                $balance += $due;
                $credit += max(0, $received - $amount);
                if ($stay->lifecycle_state === 'checked_in') $inHouse += $due;
                if ($stay->lifecycle_state === 'checked_out') $after += $due;
                if ($stay->lifecycle_state === 'confirmed') $advance += max(0, $received);
            }
            // A credit on one room never pays another room automatically.
            $state = !$complete ? 'unknown' : ($balance > 0 ? ($paid > 0 ? 'part_paid' : 'unpaid') : ($credit > 0 ? 'credit' : 'paid'));
            if ($allOpen && $complete && $balance === 0) continue;
            if (!$complete) {
                $summary['incomplete']++;
            } else {
                $summary['inHouseMinor'] += $inHouse;
                $summary['afterCheckoutMinor'] += $after;
                $summary['advanceMinor'] += $advance;
                $summary['outstandingMinor'] += $balance;
                if ($state === 'unpaid') $summary['unpaid']++;
                if ($state === 'part_paid') $summary['partPaid']++;
            }
            $rows[] = [
                'bookingId' => (string) $primary->id, 'reference' => (string) $primary->reference,
                'guestName' => $primary->first_name === null ? null : trim($primary->first_name.' '.$primary->last_name),
                'rooms' => $stays->pluck('number')->filter(fn ($n) => $n !== null)->map(fn ($n) => (string) $n)->unique()->values(),
                'roomCount' => $stays->count(), 'status' => $status,
                'checkIn' => (string) $stays->min('check_in'), 'checkOut' => (string) $stays->max('check_out'),
                'roomMinor' => $complete ? $room : null,
                'extrasMinor' => $complete && $extrasAvailable ? $extra : null,
                'channelMinor' => null, 'taxMinor' => null,
                'adjustmentsMinor' => $complete && $extrasAvailable ? $adjustment : null,
                'totalMinor' => $complete ? $total : null, 'paidMinor' => $complete ? $paid : null,
                'balanceMinor' => $complete ? $balance : null, 'creditMinor' => $complete ? $credit : null,
                'pendingMinor' => $complete ? $pending : null, 'state' => $state,
            ];
        }
        return response()->json(['data' => [
            'hotelId' => (string) $hotelId, 'currency' => $currency,
            'from' => $input['from'], 'to' => $input['to'], 'basis' => $input['basis'], 'openOnly' => $allOpen,
            'summary' => $summary, 'rows' => $rows,
            'scope' => 'current_provisional_consolidated_booking_balances',
        ]])->header('Cache-Control', 'private, no-store');
    }
}
