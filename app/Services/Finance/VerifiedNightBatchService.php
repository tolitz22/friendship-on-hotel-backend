<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\ActiveFolioEntryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class VerifiedNightBatchService
{
    public const LIMIT = 25;

    private function enabled(int $hotelId): bool
    {
        $activation = app(BookingTaxChargeActivation::class);
        return config('financial_accounting.enable_verified_tax_batches', false)
            && config('financial_accounting.enable_verified_tax_assessment', false)
            && $activation->requested($hotelId) && $activation->ready();
    }

    public function queue(int $hotelId, int $actorId, string $action, int $after = 0): array
    {
        $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->first();
        $date = $clock?->business_date;
        $enabled = $this->enabled($hotelId) && $clock?->status === 'open'
            && !DB::table('financial_day_closes')->where('hotel_id', $hotelId)->where('business_date', $date)->exists();
        if (!$enabled) return ['enabled' => false, 'businessDate' => $date, 'rows' => [], 'nextAfter' => null];

        $rows = $this->candidates($hotelId, (string) $date, $actorId, $action)
            ->where('e.id', '>', $after)->orderBy('e.id')->limit(self::LIMIT + 1)->get();
        return ['enabled' => true, 'businessDate' => $date,
            'rows' => $rows->take(self::LIMIT)->map(fn ($r) => $this->present($r, $hotelId, $actorId, $action))->values()->all(),
            'nextAfter' => $rows->count() > self::LIMIT ? (string) $rows[self::LIMIT - 1]->entry_id : null];
    }

    private function candidates(int $hotelId, string $date, int $actorId, string $action)
    {
        $query = ActiveFolioEntryScope::apply(DB::table('folio_entries as e'), 'e')
            ->join('reservation_folios as f', 'f.id', '=', 'e.folio_id')
            ->join('reservation_records as r', 'r.id', '=', 'f.reservation_record_id')
            ->join('folio_night_tax_charge_evidence as t', 't.folio_entry_id', '=', 'e.id')
            ->leftJoin('financial_folio_night_assessments as a', function ($join) {
                $join->on('a.folio_entry_id', '=', 'e.id')->on('a.hotel_id', '=', 'e.hotel_id');
            })
            ->where('e.hotel_id', $hotelId)->where('f.hotel_id', $hotelId)
            ->where('r.hotel_id', $hotelId)->where('t.hotel_id', $hotelId)
            ->whereColumn('t.folio_id', 'f.id')->whereColumn('t.reservation_record_id', 'r.id')
            ->whereColumn('t.stay_date', 'e.stay_date')->whereColumn('t.gross_minor', 'e.amount_minor')
            ->where('t.base_minor', '>', 0)->where('t.tax_minor', '>=', 0)
            ->whereRaw('t.base_minor + t.tax_minor = t.gross_minor')
            ->where('e.amount_minor', '<=', 1000000000000)
            ->where('f.currency', 'PHP')->where('e.entry_type', 'room_night')->where('e.stay_date', $date)
            ->where('r.check_in', '<=', $date)->where('r.check_out', '>', $date)
            ->whereIn('r.lifecycle_state', ['checked_in', 'checked_out'])
            ->select('e.id as entry_id', 'r.id as booking_id', 'r.reference', 'e.stay_date', 'e.amount_minor',
                't.tax_policy_id', 't.base_minor', 't.tax_minor', 't.review_token', 'a.id as assessment_id',
                'a.status as assessment_status', 'a.prepared_by', 'a.payload_sha256', 'a.source_journal_id');
        if (Schema::hasTable('folio_settlement_signoffs')) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('folio_settlement_signoffs as s')
                ->whereColumn('s.hotel_id', 'e.hotel_id')->whereColumn('s.folio_id', 'f.id'));
        }
        if ($action === 'prepare') {
            $query->whereNull('a.id');
        } else {
            $query->where('a.benefit_kind', 'none')->where('a.folio_credit_minor', 0)
                ->whereColumn('a.folio_id', 'f.id')->whereColumn('a.reservation_record_id', 'r.id')
                ->whereColumn('a.stay_date', 'e.stay_date')->where('a.eligible_gross_minor', 0)
                ->whereColumn('a.tax_policy_id', 't.tax_policy_id')->whereColumn('a.gross_minor', 't.gross_minor')
                ->whereColumn('a.vat_minor', 't.tax_minor')->whereColumn('a.room_revenue_minor', 't.base_minor')
                ->whereColumn('a.payable_minor', 't.gross_minor')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_folio_night_corrections as c')
                    ->whereColumn('c.hotel_id', 'e.hotel_id')->whereColumn('c.assessment_id', 'a.id'));
            if ($action === 'approve') {
                $query->where('a.status', 'pending')->where('a.prepared_by', '!=', $actorId);
            } elseif ($action === 'recognize') {
                $query->where('a.status', 'approved')->whereNotNull('a.source_journal_id')
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_room_revenue_recognitions as n')
                        ->whereColumn('n.hotel_id', 'e.hotel_id')->whereColumn('n.source_journal_id', 'a.source_journal_id')
                        ->whereColumn('n.stay_date', 'e.stay_date'));
            } else {
                throw ValidationException::withMessages(['action' => 'Unknown batch operation.']);
            }
        }
        return $query;
    }

    private function present(object $row, int $hotelId, int $actorId, string $action): array
    {
        return ['entryId' => (string) $row->entry_id, 'bookingId' => (string) $row->booking_id,
            'reference' => $row->reference, 'stayDate' => $row->stay_date,
            'grossMinor' => (int) $row->amount_minor, 'netMinor' => (int) $row->base_minor,
            'vatMinor' => (int) $row->tax_minor, 'assessmentId' => $row->assessment_id === null ? null : (string) $row->assessment_id,
            'preparedBy' => $row->prepared_by === null ? null : (string) $row->prepared_by,
            'reviewToken' => hash_hmac('sha256', json_encode([$hotelId, $actorId, $action, (string) $row->entry_id, (string) $row->booking_id,
                $row->stay_date, (int) $row->amount_minor, (int) $row->base_minor, (int) $row->tax_minor,
                (string) $row->tax_policy_id, $row->review_token, $row->assessment_id,
                $row->assessment_status, $row->prepared_by, $row->payload_sha256, $row->source_journal_id], JSON_THROW_ON_ERROR), (string) config('app.key'))];
    }

    public function execute(int $hotelId, int $actorId, string $date, string $action, array $items): array
    {
        return DB::transaction(function () use ($hotelId, $actorId, $date, $action, $items) {
            $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->lockForUpdate()->first();
            if (!$this->enabled($hotelId) || $clock?->status !== 'open' || (string) $clock->business_date !== $date
                || DB::table('financial_day_closes')->where('hotel_id', $hotelId)->where('business_date', $date)->exists()) {
                throw ValidationException::withMessages(['businessDate' => 'Batch activation or business date changed. Reload the queue.']);
            }
            $ids = array_column($items, 'entryId');
            if (count($ids) < 1 || count($ids) > self::LIMIT || count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['items' => 'Select 1 to 25 distinct room nights.']);
            }
            $rows = $this->candidates($hotelId, $date, $actorId, $action)->whereIn('e.id', $ids)
                ->orderBy('e.id')->get()->keyBy('entry_id');
            if ($rows->count() !== count($ids)) {
                throw ValidationException::withMessages(['items' => 'A selected room night is no longer eligible. Reload the queue.']);
            }
            foreach ($items as $item) {
                $row = $rows->get($item['entryId']);
                if ($row === null || !hash_equals($this->present($row, $hotelId, $actorId, $action)['reviewToken'], $item['reviewToken'])) {
                    throw ValidationException::withMessages(['items' => 'A selected room night changed or is no longer eligible. Reload the queue.']);
                }
            }
            $service = app(FolioNightAssessmentService::class);
            $results = [];
            foreach ($rows as $row) {
                $id = (int) $row->entry_id;
                // Existing services validate evidence, policy, independent review,
                // journal uniqueness and period locks. Any failure rolls back all.
                if ($action === 'prepare') {
                    $result = $service->prepareVerified($hotelId, (int) $row->booking_id, $id, $actorId);
                    $results[] = ['entryId' => (string) $id, 'assessmentId' => $result['id']];
                } elseif ($action === 'approve') {
                    $result = $service->approve($hotelId, (int) $row->assessment_id, $actorId);
                    $results[] = ['entryId' => (string) $id, 'assessmentId' => $result['id']];
                } else {
                    $journal = $service->recognize($hotelId, (int) $row->assessment_id, $actorId);
                    $results[] = ['entryId' => (string) $id, 'journalId' => (string) $journal];
                }
            }
            return ['action' => $action, 'businessDate' => $date, 'processed' => count($results), 'results' => $results];
        }, 3);
    }
}
