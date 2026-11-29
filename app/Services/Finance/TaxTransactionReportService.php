<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TaxTransactionReportService
{
    public const PAGE_SIZE = 50;
    public const EXPORT_LIMIT = 5000;

    public function rows(int $hotelId, array $filter, bool $export = false): array
    {
        return DB::transaction(function () use ($hotelId, $filter, $export): array {
            DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->lockForUpdate()->first();
            $query = $this->query($hotelId, $filter);
            $size = $export ? self::EXPORT_LIMIT : self::PAGE_SIZE;
            $after = $export ? 0 : (int) ($filter['after'] ?? 0);
            $id = $filter['kind'] === 'sales' ? 'a.id' : 'j.id';
            $rows = $query->where($id, '>', $after)->orderBy($id)->limit($size + 1)->get();
            if ($export && $rows->count() > $size) {
                throw ValidationException::withMessages(['range' => 'Export exceeds 5,000 transactions. Narrow the dates or filters. No partial export was generated.']);
            }
            $data = $rows->take($size)->map(fn ($row) => $this->present($filter['kind'], $row))->values()->all();
            return ['kind' => $filter['kind'], 'from' => $filter['from'], 'to' => $filter['to'],
                'classification' => $filter['classification'] ?? null, 'sourceType' => $filter['sourceType'] ?? null,
                'date' => $filter['date'] ?? null, 'rows' => $data,
                'nextAfter' => $rows->count() > $size ? $data[count($data)-1]['id'] : null,
                'exportComplete' => $export, 'currency' => 'PHP'];
        }, 3);
    }

    private function query(int $hotelId, array $filter)
    {
        $report = new TaxSummaryReportService();
        if ($filter['kind'] === 'sales') {
            $query = $report->salesQuery($hotelId, $filter['from'], $filter['to'])
                ->leftJoin('reservation_records as r', function ($join) {
                    $join->on('r.id', '=', 'a.reservation_record_id')->on('r.hotel_id', '=', 'a.hotel_id');
                })
                ->select('a.id', 'a.reservation_record_id', 'r.reference', 'a.stay_date', 'j.business_date',
                    'a.folio_entry_id', 'a.tax_policy_id', 'p.price_mode', 'p.rate_bps', 'a.benefit_kind',
                    'a.gross_minor', 'a.folio_credit_minor', 'a.room_revenue_minor', 'a.vat_minor', 'a.payable_minor',
                    'a.source_journal_id', 'a.vat_journal_id', 'a.benefit_journal_id')
                ->selectRaw(TaxSummaryReportService::CLASSIFICATION.' as classification');
            if (isset($filter['classification'])) {
                $query->whereRaw('('.TaxSummaryReportService::CLASSIFICATION.') = ?', [$filter['classification']]);
            }
            return $query;
        }
        $query = $report->ledgerQuery($hotelId)->whereBetween('j.business_date', [$filter['from'], $filter['to']])
            ->select('j.id', 'j.business_date', 'j.source_type', 'j.source_reference', 'j.reverses_journal_id')
            ->selectRaw('SUM(l.credit_minor) as credits, SUM(l.debit_minor) as debits')
            ->groupBy('j.id', 'j.business_date', 'j.source_type', 'j.source_reference', 'j.reverses_journal_id');
        if (isset($filter['sourceType'])) $query->where('j.source_type', $filter['sourceType']);
        if (isset($filter['date'])) $query->where('j.business_date', $filter['date']);
        return $query;
    }

    private function present(string $kind, object $row): array
    {
        $base = ['id' => (string) $row->id, 'businessDate' => $row->business_date];
        if ($kind === 'ledger') {
            $credit = (int) $row->credits; $debit = (int) $row->debits;
            return [...$base, 'sourceType' => $row->source_type, 'sourceReference' => $row->source_reference,
                'reversesJournalId' => $row->reverses_journal_id === null ? null : (string) $row->reverses_journal_id,
                'creditMinor' => $credit, 'debitMinor' => $debit, 'netMinor' => $credit - $debit];
        }
        return [...$base, 'bookingId' => (string) $row->reservation_record_id, 'reference' => $row->reference,
            'stayDate' => $row->stay_date, 'folioEntryId' => (string) $row->folio_entry_id,
            'classification' => $row->classification, 'taxPolicyId' => (string) $row->tax_policy_id,
            'priceMode' => $row->price_mode, 'rateBps' => $row->rate_bps === null ? null : (int) $row->rate_bps,
            'benefitKind' => $row->benefit_kind, 'grossMinor' => (int) $row->gross_minor,
            'benefitCreditMinor' => (int) $row->folio_credit_minor, 'netMinor' => (int) $row->room_revenue_minor,
            'vatMinor' => (int) $row->vat_minor, 'payableMinor' => (int) $row->payable_minor,
            'sourceJournalId' => (string) $row->source_journal_id,
            'vatJournalId' => $row->vat_journal_id === null ? null : (string) $row->vat_journal_id,
            'benefitJournalId' => $row->benefit_journal_id === null ? null : (string) $row->benefit_journal_id];
    }

    public function detail(int $hotelId, array $filter, int $id): array
    {
        return DB::transaction(function () use ($hotelId, $filter, $id): array {
            DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->lockForUpdate()->first();
            $kind = $filter['kind'];
            $row = $this->query($hotelId, $filter)->where($kind === 'sales' ? 'a.id' : 'j.id', $id)->first();
            abort_unless($row !== null, 404);
            $data = $this->present($kind, $row);
            $assessmentId = $kind === 'sales' ? $id : null;
            if ($kind === 'ledger' && ctype_digit((string) $row->source_reference)) {
                if ($row->source_type === 'vat_liability') {
                    $assessmentId = DB::table('financial_folio_night_assessments')->where('hotel_id', $hotelId)
                        ->where('id', $row->source_reference)->where('vat_journal_id', $id)->value('id');
                } elseif ($row->source_type === 'folio_tax_correction') {
                    $assessmentId = DB::table('financial_folio_night_corrections')->where('hotel_id', $hotelId)
                        ->where('id', $row->source_reference)->where('journal_id', $id)->value('assessment_id');
                }
            }
            $corrections = $assessmentId === null ? collect() : DB::table('financial_folio_night_corrections as c')
                ->join('financial_posting_journals as j', 'j.id', '=', 'c.journal_id')
                ->where('c.hotel_id', $hotelId)->where('j.hotel_id', $hotelId)
                ->where('c.assessment_id', $assessmentId)->where('c.status', 'approved')
                ->where('j.business_date', '<=', $filter['to'])->orderBy('c.id')->limit(101)
                ->get(['c.id', 'c.journal_id', 'j.business_date', 'c.vat_minor', 'c.room_revenue_minor', 'c.folio_credit_minor']);
            $journalIds = $kind === 'sales' ? array_filter([$row->source_journal_id, $row->vat_journal_id, $row->benefit_journal_id]) : [$id];
            $journalIds = array_values(array_unique(array_merge($journalIds, $corrections->take(100)->pluck('journal_id')->all())));
            // Include direct reversals of linked journals through the report end date.
            $reversalIds = DB::table('financial_posting_journals')->where('hotel_id', $hotelId)
                ->whereIn('reverses_journal_id', $journalIds)->where('business_date', '<=', $filter['to'])->pluck('id')->all();
            $journalIds = array_values(array_unique(array_merge($journalIds, $reversalIds)));
            $linkedAssessment = $assessmentId === null ? null : DB::table('financial_folio_night_assessments as a')
                ->leftJoin('reservation_records as r', function ($join) {
                    $join->on('r.id', '=', 'a.reservation_record_id')->on('r.hotel_id', '=', 'a.hotel_id');
                })
                ->where('a.hotel_id', $hotelId)->where('a.id', $assessmentId)
                ->first(['a.id', 'a.reservation_record_id', 'r.reference', 'a.tax_policy_id', 'a.stay_date']);
            $journals = DB::table('financial_posting_journals')->where('hotel_id', $hotelId)
                ->whereIn('id', $journalIds)->where('business_date', '<=', $filter['to'])->orderBy('id')->get();
            $lines = DB::table('financial_posting_lines')->whereIn('journal_id', $journals->pluck('id'))
                ->orderBy('journal_id')->orderBy('line_number')->limit(2001)->get();
            if ($lines->count() > 2000) throw ValidationException::withMessages(['detail' => 'Journal detail exceeds the safe display limit. Use the accounting ledger.']);
            $byJournal = $lines->groupBy('journal_id');
            return ['kind' => $kind, 'row' => $data, 'linkedAssessment' => $linkedAssessment === null ? null : [
                'id' => (string) $linkedAssessment->id, 'bookingId' => (string) $linkedAssessment->reservation_record_id,
                'reference' => $linkedAssessment->reference, 'taxPolicyId' => (string) $linkedAssessment->tax_policy_id,
                'stayDate' => $linkedAssessment->stay_date], 'correctionsTruncated' => $corrections->count() > 100,
                'corrections' => $corrections->take(100)->map(fn ($c) => ['id' => (string) $c->id,
                    'journalId' => (string) $c->journal_id, 'businessDate' => $c->business_date,
                    'vatMinor' => (int) $c->vat_minor, 'netMinor' => (int) $c->room_revenue_minor,
                    'benefitCreditMinor' => (int) $c->folio_credit_minor])->values()->all(),
                'journals' => $journals->map(fn ($j) => ['id' => (string) $j->id, 'sourceType' => $j->source_type,
                    'businessDate' => $j->business_date, 'sourceReference' => $j->source_reference,
                    'reversesJournalId' => $j->reverses_journal_id === null ? null : (string) $j->reverses_journal_id,
                    'lines' => ($byJournal->get($j->id) ?? collect())->map(fn ($l) => ['accountCode' => $l->account_code,
                        'debitMinor' => (int) $l->debit_minor, 'creditMinor' => (int) $l->credit_minor])->values()->all()])->all()];
        }, 3);
    }
}
