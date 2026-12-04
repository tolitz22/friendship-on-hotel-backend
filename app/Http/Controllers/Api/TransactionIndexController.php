<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TransactionIndexController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'direction' => ['nullable', 'in:in,out'],
            'account' => ['nullable', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'in:date,booking,guest,type,account,amount'],
            'order' => ['sometimes', 'in:asc,desc'],
        ]);

        // This is a read model of existing records, not a second ledger.
        // All joins retain the tenant boundary. Pending evidence stays visible
        // but is excluded from the confirmed movement totals.
        $payments = DB::table('folio_payment_records as p')
            ->join('reservation_folios as f', fn ($j) => $j->on('f.id', '=', 'p.folio_id')->on('f.hotel_id', '=', 'p.hotel_id'))
            ->join('reservation_records as b', fn ($j) => $j->on('b.id', '=', 'f.reservation_record_id')->on('b.hotel_id', '=', 'f.hotel_id'))
            ->leftJoin('users as u', 'u.id', '=', 'p.recorded_by')
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->where('p.hotel_id', $hotel->id)->where('f.currency', 'PHP')
            ->whereIn('p.status', ['pending_review', 'staff_confirmed', 'voided', 'rejected'])
            ->selectRaw("p.id as source_id, 'payment' as source, p.created_at as occurred_at, p.method as account, b.id as booking_id, b.reference as booking_reference, g.first_name as guest_first_name, g.last_name as guest_last_name, u.name as actor, p.reference as description, p.amount_minor as amount_minor, 'in' as direction, p.status as status");

        $expenses = DB::table('hotel_expenses as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.recorded_by')
            ->where('e.hotel_id', $hotel->id)->where('e.currency', 'PHP')
            ->selectRaw("e.id as source_id, 'expense' as source, e.created_at as occurred_at, e.payment_source as account, NULL as booking_id, NULL as booking_reference, NULL as guest_first_name, NULL as guest_last_name, u.name as actor, e.description as description, e.amount_minor as amount_minor, 'out' as direction, 'paid' as status");

        $refunds = DB::table('folio_refund_requests as r')
            ->join('folio_refund_disbursement_evidence as d', fn ($j) => $j->on('d.refund_request_id', '=', 'r.id')->on('d.hotel_id', '=', 'r.hotel_id'))
            ->join('folio_payment_records as p', fn ($j) => $j->on('p.id', '=', 'r.payment_record_id')->on('p.hotel_id', '=', 'r.hotel_id'))
            ->join('reservation_folios as f', fn ($j) => $j->on('f.id', '=', 'r.folio_id')->on('f.hotel_id', '=', 'r.hotel_id'))
            ->join('reservation_records as b', fn ($j) => $j->on('b.id', '=', 'f.reservation_record_id')->on('b.hotel_id', '=', 'f.hotel_id'))
            ->leftJoin('users as u', 'u.id', '=', 'd.recorded_by')
            ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
            ->where('r.hotel_id', $hotel->id)->where('f.currency', 'PHP')
            ->where('r.status', 'approved')->where('d.status', 'verified')
            ->selectRaw("r.id as source_id, 'refund' as source, d.created_at as occurred_at, 'refund' as account, b.id as booking_id, b.reference as booking_reference, g.first_name as guest_first_name, g.last_name as guest_last_name, u.name as actor, r.reason as description, r.amount_minor as amount_minor, 'out' as direction, 'verified' as status");

        $query = DB::query()->fromSub($payments->unionAll($expenses)->unionAll($refunds), 'movements');
        $timezone = $hotel->timezone ?: 'Asia/Manila';
        if (!empty($filters['from'])) $query->where('occurred_at', '>=', CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc()->toDateTimeString());
        if (!empty($filters['to'])) $query->where('occurred_at', '<', CarbonImmutable::parse($filters['to'], $timezone)->startOfDay()->addDay()->utc()->toDateTimeString());
        if (!empty($filters['direction'])) $query->where('direction', $filters['direction']);
        if (!empty($filters['account'])) $query->where('account', $filters['account']);
        if (!empty($filters['search'])) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($filters['search'])).'%';
            $query->where(function ($q) use ($term): void {
                foreach (['booking_reference','actor','description','account','guest_first_name','guest_last_name'] as $column) {
                    $q->orWhereRaw("LOWER($column) LIKE LOWER(?) ESCAPE '!'", [$term]);
                }
            });
        }
        $incoming = (int) (clone $query)->where('direction', 'in')->where('status', 'staff_confirmed')->sum('amount_minor');
        $outgoing = (int) (clone $query)->where('direction', 'out')->sum('amount_minor');
        $pending = (int) (clone $query)->where('status', 'pending_review')->sum('amount_minor');
        $accounts = (clone $query)->where(function ($q): void {
            $q->where('direction', 'out')->orWhere(fn ($in) => $in->where('direction', 'in')->where('status', 'staff_confirmed'));
        })->select('account')->selectRaw("COUNT(*) as transaction_count, SUM(CASE WHEN direction = 'in' THEN amount_minor ELSE 0 END) as incoming, SUM(CASE WHEN direction = 'out' THEN amount_minor ELSE 0 END) as outgoing")
            ->groupBy('account')->orderBy('account')->get()->map(fn ($row) => [
                'account' => $row->account, 'transactions' => (int) $row->transaction_count,
                'incomingMinor' => (int) $row->incoming, 'outgoingMinor' => (int) $row->outgoing,
                'netMinor' => (int) $row->incoming - (int) $row->outgoing,
            ])->values();
        $sort = $filters['sort'] ?? 'date';
        $order = $filters['order'] ?? 'desc';
        if ($sort === 'amount') {
            $query->orderByRaw("CASE WHEN direction = 'out' THEN -amount_minor ELSE amount_minor END ".$order);
        } else {
            $column = match ($sort) {
                'booking' => 'booking_reference', 'guest' => 'guest_first_name',
                'type' => 'source', 'account' => 'account', default => 'occurred_at',
            };
            $query->orderBy($column, $order);
            if ($sort === 'guest') $query->orderBy('guest_last_name', $order);
        }
        $page = $query->orderByDesc('occurred_at')->orderBy('source')->orderByDesc('source_id')->paginate((int) ($filters['per_page'] ?? 25));
        return response()->json([
            'data' => $page->getCollection()->map(fn ($row) => [
                'id' => $row->source.'-'.$row->source_id, 'source' => $row->source,
                'occurredAt' => CarbonImmutable::parse($row->occurred_at, 'UTC')->toIso8601String(),
                'account' => $row->account, 'bookingId' => $row->booking_id === null ? null : (string) $row->booking_id,
                'bookingReference' => $row->booking_reference, 'createdBy' => $row->actor,
                'guestName' => $row->guest_first_name === null ? null : trim($row->guest_first_name.' '.$row->guest_last_name),
                'description' => $row->description, 'amountMinor' => (int) $row->amount_minor,
                'direction' => $row->direction, 'status' => $row->status, 'sourceId' => (string) $row->source_id,
            ])->values(),
            'meta' => ['hotelId' => (string) $hotel->id, 'currency' => 'PHP', 'timezone' => $timezone,
                'page' => $page->currentPage(), 'totalPages' => $page->lastPage(), 'total' => $page->total()],
            'accounts' => $accounts,
            'summary' => ['incomingMinor' => $incoming, 'outgoingMinor' => $outgoing, 'netMinor' => $incoming - $outgoing, 'pendingMinor' => $pending],
        ])->header('Cache-Control', 'private, no-store');
    }
}
