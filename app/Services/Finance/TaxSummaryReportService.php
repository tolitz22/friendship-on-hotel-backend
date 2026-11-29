<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TaxSummaryReportService
{
    public function report(int $hotelId, string $from, string $to): array
    {
        return DB::transaction(function () use ($hotelId, $from, $to): array {
            // Consistent with journal posting and independent tax approval.
            // Lock does not create or alter any accounting records.
            $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->lockForUpdate()->first();

            $sales = $this->salesQuery($hotelId, $from, $to)
                ->selectRaw(self::CLASSIFICATION." as classification,
                    COUNT(*) as night_count, SUM(a.gross_minor) as gross, SUM(a.folio_credit_minor) as credits,
                    SUM(a.room_revenue_minor) as net, SUM(a.vat_minor) as vat, SUM(a.payable_minor) as payable")
                ->groupByRaw(self::CLASSIFICATION)
                ->get();

            // Include every VAT_PAYABLE movement, including reversals and
            // remittances if recorded. Never infer tax collected from payments.
            $ledger = $this->ledgerQuery($hotelId);
            $opening = (clone $ledger)->where('j.business_date', '<', $from)
                ->selectRaw('COALESCE(SUM(l.credit_minor), 0) as credits, COALESCE(SUM(l.debit_minor), 0) as debits')->first();
            $movements = (clone $ledger)->whereBetween('j.business_date', [$from, $to])
                ->selectRaw('j.business_date, j.source_type, SUM(l.credit_minor) as credits, SUM(l.debit_minor) as debits, COUNT(DISTINCT j.id) as journal_count')
                ->groupBy('j.business_date', 'j.source_type')->orderBy('j.business_date')->orderBy('j.source_type')->get();
            $openingMinor = (int) $opening->credits - (int) $opening->debits;
            $result = $this->summarize($sales, $movements, $openingMinor);

            // Original assessments are not restated after corrections. Show
            // the count of reversed original sources separately for review.
            $reversed = DB::table('financial_folio_night_assessments as a')
                ->join('financial_posting_journals as j', 'j.id', '=', 'a.source_journal_id')
                ->where('a.hotel_id', $hotelId)->where('j.hotel_id', $hotelId)
                ->where('a.status', 'approved')->whereBetween('j.business_date', [$from, $to])
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('financial_posting_journals as rev')
                    ->whereColumn('rev.hotel_id', 'j.hotel_id')->whereColumn('rev.reverses_journal_id', 'j.id')
                    ->where('rev.business_date', '<=', $to))->count();
            return [
                'from' => $from, 'to' => $to, 'currency' => 'PHP', 'readOnly' => true,
                'basis' => 'original_assessment_posting_date_and_vat_ledger',
                'businessDate' => $clock?->business_date,
                'reversedOriginalSourceCount' => $reversed,
                ...$result,
            ];
        }, 3);
    }

    public const CLASSIFICATION = "CASE WHEN a.benefit_kind <> 'none' THEN 'statutory_benefit' WHEN p.classification IN ('vat_standard','vat_zero','vat_exempt','non_vat') THEN p.classification ELSE 'unclassified' END";

    public function salesQuery(int $hotelId, string $from, string $to): \Illuminate\Database\Query\Builder
    {
        return DB::table('financial_folio_night_assessments as a')
                ->join('financial_posting_journals as j', 'j.id', '=', 'a.source_journal_id')
                ->leftJoin('financial_tax_policies as p', function ($join) {
                    $join->on('p.id', '=', 'a.tax_policy_id')->on('p.hotel_id', '=', 'a.hotel_id');
                })
                ->where('a.hotel_id', $hotelId)->where('j.hotel_id', $hotelId)
                ->where('a.status', 'approved')->where('j.currency', 'PHP')
                ->where('j.source_type', 'folio_deferred')->whereNull('j.reverses_journal_id')
                ->whereBetween('j.business_date', [$from, $to]);
    }

    public function ledgerQuery(int $hotelId): \Illuminate\Database\Query\Builder
    {
        return DB::table('financial_posting_journals as j')
                ->join('financial_posting_lines as l', 'l.journal_id', '=', 'j.id')
                ->where('j.hotel_id', $hotelId)->where('j.currency', 'PHP')
                ->where('l.account_code', 'VAT_PAYABLE');
    }

    public function summarize(iterable $sales, iterable $movements, int $opening): array
    {
        $classes = ['vat_standard','vat_zero','vat_exempt','non_vat','statutory_benefit','unclassified'];
        $categories = [];
        foreach ($classes as $class) {
            $categories[$class] = ['classification' => $class, 'nightCount' => 0, 'grossMinor' => 0,
                'benefitCreditMinor' => 0, 'netMinor' => 0, 'vatMinor' => 0, 'payableMinor' => 0];
        }
        foreach ($sales as $row) {
            $class = in_array($row->classification, $classes, true) ? $row->classification : 'unclassified';
            $values = ['nightCount' => (int) $row->night_count, 'grossMinor' => (int) $row->gross,
                'benefitCreditMinor' => (int) $row->credits, 'netMinor' => (int) $row->net,
                'vatMinor' => (int) $row->vat, 'payableMinor' => (int) $row->payable];
            if (min($values) < 0 || $values['grossMinor'] !== $values['benefitCreditMinor'] + $values['payableMinor']
                || $values['payableMinor'] !== $values['netMinor'] + $values['vatMinor']) {
                throw ValidationException::withMessages(['report' => 'Original assessment totals do not reconcile.']);
            }
            foreach ($values as $key => $value) $categories[$class][$key] += $value;
        }
        $totals = [];
        foreach (['nightCount','grossMinor','benefitCreditMinor','netMinor','vatMinor','payableMinor'] as $key) {
            $totals[$key] = array_sum(array_column($categories, $key));
        }
        $credits = $debits = $output = $corrections = $other = 0;
        $daily = [];
        $sources = [];
        foreach ($movements as $row) {
            $credit = (int) $row->credits;
            $debit = (int) $row->debits;
            if ($credit < 0 || $debit < 0) throw ValidationException::withMessages(['report' => 'Invalid VAT ledger amounts.']);
            $net = $credit - $debit;
            $credits += $credit;
            $debits += $debit;
            $type = $row->source_type;
            if ($type === 'vat_liability') $output += $net;
            elseif ($type === 'folio_tax_correction') $corrections += $net;
            else $other += $net;
            foreach ([['key' => $row->business_date, 'field' => 'date'], ['key' => $type, 'field' => 'sourceType']] as $group) {
                if ($group['field'] === 'date') $bucket = &$daily;
                else $bucket = &$sources;
                $key = $group['key'];
                $bucket[$key] ??= [$group['field'] => $key, 'creditMinor' => 0, 'debitMinor' => 0, 'netMinor' => 0, 'journalCount' => 0];
                $bucket[$key]['creditMinor'] += $credit;
                $bucket[$key]['debitMinor'] += $debit;
                $bucket[$key]['netMinor'] += $net;
                $bucket[$key]['journalCount'] += (int) $row->journal_count;
                unset($bucket);
            }
        }
        return ['categories' => array_values($categories), 'originalAssessments' => $totals,
            'liability' => ['openingMinor' => $opening, 'creditMinor' => $credits, 'debitMinor' => $debits,
                'netMovementMinor' => $credits - $debits, 'closingMinor' => $opening + $credits - $debits,
                'outputVatMovementMinor' => $output, 'correctionMovementMinor' => $corrections, 'otherMovementMinor' => $other],
            'dailyMovements' => array_values($daily), 'sourceMovements' => array_values($sources)];
    }
}
