<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ComplimentaryAuthorizationController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $start = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $end = CarbonImmutable::parse($input['to'], $zone)->startOfDay()->addDay();
        abort_if($end->gt($start->addDays(366)), 422, 'Select at most 366 calendar days.');

        // Original authorization cohort, including subsequently cancelled stays.
        $page = DB::table('reservation_records as r')
            ->leftJoin('guests as g', function ($join): void {
                $join->on('g.id', '=', 'r.guest_id')->on('g.hotel_id', '=', 'r.hotel_id');
            })->leftJoin('rooms as rm', function ($join): void {
                $join->on('rm.id', '=', 'r.assigned_room_id')->on('rm.hotel_id', '=', 'r.hotel_id');
            })->leftJoin('users as u', 'u.id', '=', 'r.complimentary_authorized_by')
            ->leftJoin('reservation_folios as f', function ($join): void {
                $join->on('f.reservation_record_id', '=', 'r.id')->on('f.hotel_id', '=', 'r.hotel_id');
            })->where('r.hotel_id', $hotel->id)->where('r.is_complimentary', true)
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($dated) use ($start, $end): void {
                    $dated->where('r.complimentary_authorized_at', '>=', $start->utc()->toDateTimeString())
                        ->where('r.complimentary_authorized_at', '<', $end->utc()->toDateTimeString());
                })->orWhereNull('r.complimentary_authorized_at');
            })->orderByDesc('r.complimentary_authorized_at')->orderByDesc('r.id')
            ->paginate(25, ['r.id', 'r.reference', 'r.lifecycle_state', 'r.check_in', 'r.check_out',
                'r.complimentary_authorized_by', 'r.complimentary_authorized_at', 'r.complimentary_reason',
                'r.complimentary_remarks', 'r.complimentary_room_value_minor', 'g.first_name', 'g.last_name',
                'rm.number as room_number', 'u.name as authorizer_name', 'f.currency']);

        $extensions = DB::table('reservation_booking_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.hotel_id', $hotel->id)
            ->whereIn('e.reservation_record_id', $page->getCollection()->pluck('id')->all())
            ->where('e.event_type', 'stay_extended')
            ->orderBy('e.id')->get(['e.id', 'e.reservation_record_id', 'e.actor_id', 'u.name as actor_name', 'e.note', 'e.created_at'])
            ->groupBy('reservation_record_id');

        return response()->json(['data' => [
            'hotelId' => (string) $hotel->id, 'from' => $input['from'], 'to' => $input['to'],
            'rows' => $page->getCollection()->map(fn ($r) => [
                'id' => (string) $r->id, 'reference' => $r->reference, 'status' => $r->lifecycle_state,
                'guestName' => $r->first_name === null ? null : trim($r->first_name.' '.($r->last_name ?? '')),
                'roomNumber' => $r->room_number, 'checkIn' => $r->check_in, 'checkOut' => $r->check_out,
                'authorizedBy' => $r->complimentary_authorized_by === null ? null : (string) $r->complimentary_authorized_by,
                'authorizerName' => $r->authorizer_name, 'authorizedAt' => $r->complimentary_authorized_at,
                'reason' => $r->complimentary_reason, 'remarks' => $r->complimentary_remarks,
                'currentWaivedValueMinor' => $r->complimentary_room_value_minor === null ? null : (int) $r->complimentary_room_value_minor,
                'currency' => $r->currency,
                'extensions' => $extensions->get($r->id, collect())->map(fn ($e) => [
                    'id' => (string) $e->id, 'actorId' => (string) $e->actor_id,
                    'actorName' => $e->actor_name, 'note' => $e->note, 'createdAt' => $e->created_at,
                ])->values(),
            ])->values(),
            'page' => $page->currentPage(), 'totalPages' => $page->lastPage(), 'total' => $page->total(),
        ], 'meta' => ['dateBasis' => 'original_authorization_date_or_missing', 'valueBasis' => 'current_whole_stay_not_original_approval_amount']])
            ->header('Cache-Control', 'private, no-store');
    }
}
