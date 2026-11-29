<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\TaxSummaryReportService;
use PHPUnit\Framework\TestCase;

final class TaxSummaryReportServiceTest extends TestCase
{
    private function sale(string $class, int $net, int $vat, int $credit = 0): object
    {
        return (object) ['classification' => $class, 'night_count' => 1,
            'gross' => $net + $vat + $credit, 'credits' => $credit,
            'net' => $net, 'vat' => $vat, 'payable' => $net + $vat];
    }

    private function movement(string $type, int $credit, int $debit, string $date = '2026-11-30'): object
    {
        return (object) ['business_date' => $date, 'source_type' => $type,
            'credits' => $credit, 'debits' => $debit, 'journal_count' => 1];
    }

    public function test_original_assessments_and_posted_liability_are_separate(): void
    {
        $report = (new TaxSummaryReportService())->summarize([
            $this->sale('vat_standard', 250000, 30000),
            $this->sale('vat_zero', 150000, 0),
            $this->sale('vat_exempt', 100000, 0),
            $this->sale('non_vat', 200000, 0),
            $this->sale('statutory_benefit', 160000, 0, 40000),
        ], [
            $this->movement('vat_liability', 30000, 0),
            $this->movement('folio_tax_correction', 0, 5000),
            $this->movement('vat_remittance', 0, 10000),
        ], 40000);
        self::assertSame(5, $report['originalAssessments']['nightCount']);
        self::assertSame(860000, $report['originalAssessments']['netMinor']);
        self::assertSame(30000, $report['originalAssessments']['vatMinor']);
        self::assertSame(40000, $report['originalAssessments']['benefitCreditMinor']);
        self::assertSame(15000, $report['liability']['netMovementMinor']);
        self::assertSame(55000, $report['liability']['closingMinor']);
        self::assertSame(-5000, $report['liability']['correctionMovementMinor']);
        self::assertSame(-10000, $report['liability']['otherMovementMinor']);
        self::assertSame(3, $report['dailyMovements'][0]['journalCount']);
    }

    public function test_empty_period_retains_opening_balance(): void
    {
        $report = (new TaxSummaryReportService())->summarize([], [], 12345);
        self::assertCount(6, $report['categories']);
        self::assertSame(0, $report['originalAssessments']['netMinor']);
        self::assertSame(12345, $report['liability']['closingMinor']);
        self::assertSame([], $report['dailyMovements']);
    }

    public function test_unknown_policy_is_not_assumed_vat_exempt(): void
    {
        $report = (new TaxSummaryReportService())->summarize([$this->sale('unknown', 250000, 0)], [], 0);
        $categories = array_column($report['categories'], null, 'classification');
        self::assertSame(1, $categories['unclassified']['nightCount']);
        self::assertSame(0, $categories['vat_exempt']['nightCount']);
    }

    public function test_debit_balance_and_daily_totals_are_preserved(): void
    {
        $report = (new TaxSummaryReportService())->summarize([], [
            $this->movement('vat_liability', 10000, 0, '2026-11-29'),
            $this->movement('other_reversal', 0, 20000),
        ], 0);
        self::assertSame(-10000, $report['liability']['closingMinor']);
        self::assertSame([10000, -20000], array_column($report['dailyMovements'], 'netMinor'));
    }
}
