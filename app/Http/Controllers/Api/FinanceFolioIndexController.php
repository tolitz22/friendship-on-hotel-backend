<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only, tenant-scoped cashier work queue. Never computes a final payable
 * amount or presents staff-confirmed funds as independently verified money.
 * Financial mutations remain in the existing auditable domain services.
 */
final class FinanceFolioIndexController
{
    public function __invoke(Request $request, Hotel $hotel, FolioAccountingService $accounting): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'search' => ['sometimes', 'string', 'max:120'],
            'grouped' => ['sometimes', 'boolean'],
            'receipt_eligible' => ['sometimes', 'boolean'],
        ]);
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? 20);
        $search = trim((string) ($input['search'] ?? ''));

        $nameExpr = DB::connection()->getDriverName() === 'mysql'
            ? "CONCAT(g.first_name, ' ', g.last_name)"
            : "(g.first_name || ' ' || g.last_name)";
        $query = DB::table('reservation_folios as f')
            ->join('reservation_records as b', function ($join): void {
                $join->on('b.id', '=', 'f.reservation_record_id')
                    ->on('b.hotel_id', '=', 'f.hotel_id');
            })
            ->leftJoin('guests as g', function ($join): void {
                $join->on('g.id', '=', 'b.guest_id')
                    ->on('g.hotel_id', '=', 'b.hotel_id');
            })
            ->where('f.hotel_id', $hotel->id);
        if ($search !== '') {
            $query->where(function ($builder) use ($search, $nameExpr): void {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $builder->whereRaw('LOWER(b.reference) LIKE ?', [$like])
                    ->orWhereRaw('LOWER('.$nameExpr.') LIKE ?', [$like]);
                if (ctype_digit($search)) {
                    $builder->orWhere('b.id', (int) $search);
                }
            });
        }
        $grouped = $request->boolean('grouped');
        if ($request->boolean('receipt_eligible') && ! $grouped) {
            // Match the routine receipt form, not the historical billing directory.
            $query->whereIn('b.lifecycle_state', ['confirmed', 'checked_in'])
                ->where('f.currency', 'PHP');
            if (Schema::hasTable('folio_settlement_signoffs')) {
                $query->whereNotExists(function ($signed): void {
                    $signed->selectRaw('1')->from('folio_settlement_signoffs as s')
                        ->whereColumn('s.hotel_id', 'f.hotel_id')->whereColumn('s.folio_id', 'f.id');
                });
            }
            // Evaluate balances before pagination so paid bookings never consume
            // a page. Use the same charge reader and gross receipt/refund basis
            // as the settlement statement shown by the transaction modal.
            $eligibleIds = [];
            $refundEvidenceAvailable = Schema::hasTable('folio_refund_requests')
                && Schema::hasTable('folio_refund_disbursement_evidence');
            (clone $query)->select(['f.id', 'f.hotel_id', 'f.currency', 'b.id as reservation_record_id'])
                ->orderBy('f.id')->chunk(100, function ($folios) use ($hotel, $accounting, $refundEvidenceAvailable, &$eligibleIds): void {
                    $ids = $folios->pluck('id')->all();
                    $summaries = $accounting->summariesForHotel($hotel->id, $folios);
                    $recorded = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)
                        ->whereIn('folio_id', $ids)->whereIn('status', ['staff_confirmed', 'pending_review'])
                        ->groupBy('folio_id')->selectRaw('folio_id, SUM(amount_minor) as amount')
                        ->pluck('amount', 'folio_id');
                    $returned = $refundEvidenceAvailable ? DB::table('folio_refund_requests as r')
                        ->join('folio_refund_disbursement_evidence as d', function ($join): void {
                            $join->on('d.refund_request_id', '=', 'r.id')->on('d.hotel_id', '=', 'r.hotel_id');
                        })->where('r.hotel_id', $hotel->id)->whereIn('r.folio_id', $ids)
                        ->where('r.status', 'approved')->where('d.status', 'verified')
                        ->groupBy('r.folio_id')->selectRaw('r.folio_id, SUM(r.amount_minor) as amount')
                        ->pluck('amount', 'folio_id') : collect();
                    foreach ($folios as $folio) {
                        if ($summaries->get($folio->id)['netRecordedChargesMinor']
                            - (int) $recorded->get($folio->id, 0) + (int) $returned->get($folio->id, 0) > 0) {
                            $eligibleIds[] = (int) $folio->id;
                        }
                    }
                });
            $query->whereIntegerInRaw('f.id', $eligibleIds);
        }
        $accounts = collect();
        if ($grouped) {
            // Search individual folios, then resolve the canonical booking before pagination.
            $matched = $query->leftJoin('group_reservation_members as gm', function ($join): void {
                $join->on('gm.reservation_record_id', '=', 'b.id')->on('gm.hotel_id', '=', 'b.hotel_id');
            })->leftJoin('group_reservation_members as first_member', function ($join): void {
                $join->on('first_member.group_reservation_id', '=', 'gm.group_reservation_id')
                    ->on('first_member.hotel_id', '=', 'gm.hotel_id')->where('first_member.position', 1);
            })->selectRaw('COALESCE(first_member.reservation_record_id, b.id) as account_id')->distinct();
            $total = DB::query()->fromSub(clone $matched, 'accounts')->count();
            $accounts = DB::query()->fromSub($matched, 'accounts')->orderByDesc('account_id')
                ->forPage($page, $perPage)->pluck('account_id');
            $links = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->whereIn('reservation_record_id', $accounts)->get()->keyBy('reservation_record_id');
            $members = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->whereIn('group_reservation_id', $links->pluck('group_reservation_id')->unique()->all())
                ->get()->groupBy('group_reservation_id');
            $ids = $accounts->merge($members->flatten(1)->pluck('reservation_record_id'))->unique()->values();
            $rows = DB::table('reservation_records as b')
                ->leftJoin('reservation_folios as f', fn ($j) => $j->on('f.reservation_record_id', '=', 'b.id')->on('f.hotel_id', '=', 'b.hotel_id'))
                ->leftJoin('guests as g', fn ($j) => $j->on('g.id', '=', 'b.guest_id')->on('g.hotel_id', '=', 'b.hotel_id'))
                ->where('b.hotel_id', $hotel->id)->whereIn('b.id', $ids)
                ->get(['f.id as folio_id', 'f.currency', 'b.id as booking_id',
                    'b.reference', 'b.check_in', 'b.check_out', 'b.lifecycle_state', 'b.is_complimentary',
                    'g.first_name as guest_first_name', 'g.last_name as guest_last_name']);
        } else {
            $total = (clone $query)->count();
            $rows = $query->orderByDesc('b.id')->forPage($page, $perPage)
                ->get(['f.id as folio_id', 'f.currency', 'b.id as booking_id',
                    'b.reference', 'b.check_in', 'b.check_out', 'b.lifecycle_state', 'b.is_complimentary',
                    'g.first_name as guest_first_name', 'g.last_name as guest_last_name']);
        }
        // The signed-folio table is introduced by the settlement migration.
        // Older installations can still view charges, but we must not pretend
        // a settlement status has been verified when its records are missing.
        $signoffAvailable = Schema::hasTable('folio_settlement_signoffs');
        $signedFolioIds = $signoffAvailable
            ? DB::table('folio_settlement_signoffs')
                ->where('hotel_id', $hotel->id)
                ->whereIn('folio_id', $rows->pluck('folio_id')->all())
                ->pluck('folio_id')->map(fn ($id) => (string) $id)->flip()
            : collect();

        $folioIds = $rows->pluck('folio_id')->all();
        $reviewStatusAvailable = Schema::hasTable('folio_settlement_verifications')
            && Schema::hasTable('folio_refund_requests');
        $rejectedEvidence = $reviewStatusAvailable
            ? DB::table('folio_payment_records as p')
                ->join('folio_settlement_verifications as v', function ($join): void {
                    $join->on('v.payment_record_id', '=', 'p.id')->on('v.hotel_id', '=', 'p.hotel_id');
                })
                ->where('p.hotel_id', $hotel->id)->whereIn('p.folio_id', $folioIds)
                ->where('p.status', 'staff_confirmed')->where('v.status', 'rejected')
                ->distinct()->pluck('p.folio_id')->flip()
            : collect();
        $refunds = $reviewStatusAvailable
            ? DB::table('folio_refund_requests')->where('hotel_id', $hotel->id)
                ->whereIn('folio_id', $folioIds)->whereIn('status', ['requested', 'approved'])
                ->distinct()->pluck('folio_id')->flip()
            : collect();

        $summaries = $accounting->summariesForHotel($hotel->id, $rows->filter(fn ($row) => $row->folio_id !== null)->map(fn (object $row): object => (object) [
            'id' => $row->folio_id, 'hotel_id' => $hotel->id,
            'currency' => $row->currency, 'reservation_record_id' => $row->booking_id,
        ]));
        $data = $rows->filter(fn ($row) => $row->folio_id !== null)->map(function (object $row) use (
            $summaries, $signedFolioIds, $signoffAvailable, $reviewStatusAvailable, $rejectedEvidence, $refunds
        ): array {
            $summary = $summaries->get($row->folio_id);
            return [
                'bookingId' => (string) $row->booking_id,
                'folioId' => (string) $row->folio_id,
                'reference' => (string) $row->reference,
                'guestName' => $row->guest_first_name === null ? null
                    : trim((string) $row->guest_first_name.' '.(string) $row->guest_last_name),
                'checkIn' => (string) $row->check_in,
                'checkOut' => (string) $row->check_out,
                'status' => (string) $row->lifecycle_state,
                'currency' => (string) $row->currency,
                'netRecordedChargesMinor' => $summary['netRecordedChargesMinor'],
                'staffConfirmedPaymentsMinor' => $summary['staffConfirmedPaymentsMinor'],
                'pendingReviewPaymentsMinor' => $summary['pendingReviewPaymentsMinor'],
                'guestBillSettled' => $reviewStatusAvailable
                    ? $summary['netRecordedChargesMinor'] > 0
                        && $summary['staffConfirmedPaymentsMinor'] === $summary['netRecordedChargesMinor']
                        && $summary['pendingReviewPaymentsMinor'] === 0
                        && ! $rejectedEvidence->has($row->folio_id)
                        && ! $refunds->has($row->folio_id)
                    : null,
                'signed' => $signoffAvailable ? $signedFolioIds->has((string) $row->folio_id) : null,
                'provisionalOnly' => true,
            ];
        })->values();

        if ($grouped) {
            $byBooking = $data->keyBy('bookingId');
            $records = $rows->keyBy('booking_id');
            $data = $accounts->map(function ($id) use ($links, $members, $records, $byBooking): array {
                $primary = $records->get($id);
                $group = $links->get($id)?->group_reservation_id;
                $memberIds = $group === null ? [$id] : $members->get($group)->pluck('reservation_record_id')->all();
                $stays = collect($memberIds)->map(fn ($member) => $records->get($member))->filter();
                $priced = collect($memberIds)->map(fn ($member) => $byBooking->get((string) $member))->filter();
                $complete = $priced->count() === count($memberIds);
                $currencies = $priced->groupBy('currency')->map(fn ($items, $currency) => [
                    'currency' => $currency,
                    'netRecordedChargesMinor' => $items->sum('netRecordedChargesMinor'),
                    'staffConfirmedPaymentsMinor' => $items->sum('staffConfirmedPaymentsMinor'),
                    'pendingReviewPaymentsMinor' => $items->sum('pendingReviewPaymentsMinor'),
                    'outstandingMinor' => $items->sum(fn ($item) => max(0, $item['netRecordedChargesMinor'] - $item['staffConfirmedPaymentsMinor'])),
                ])->values();
                $states = $stays->pluck('lifecycle_state')->unique()->values();
                return [
                    'bookingId' => (string) $id, 'reference' => $primary->reference,
                    'guestName' => $primary->guest_first_name === null ? null : trim($primary->guest_first_name.' '.$primary->guest_last_name),
                    'groupId' => $group === null ? null : (string) $group,
                    'roomCount' => count($memberIds), 'complete' => $complete,
                    'checkIn' => (string) $stays->min('check_in'), 'checkOut' => (string) $stays->max('check_out'),
                    'status' => $states->count() === 1 ? (string) $states->first() : 'requires_review',
                    'currencies' => $currencies,
                    'signed' => $complete && $priced->every(fn ($item) => $item['signed'] === true),
                    'guestBillSettled' => $complete && $priced->every(fn ($item) => $item['guestBillSettled'] === true),
                    'provisionalOnly' => true,
                ];
            })->values();
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'page' => $page, 'perPage' => $perPage, 'total' => $total,
                ...($grouped ? ['grouped' => true, 'hotelId' => (string) $hotel->id] : []),
                'totalPages' => (int) ceil($total / $perPage),
                'amountsProvisional' => true,
                'paymentEvidenceNotIndependentlyVerified' => true,
                'signoffRecordsAvailable' => $signoffAvailable,
            ],
        ]);
    }
}
