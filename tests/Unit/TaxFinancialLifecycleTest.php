<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\BookingTaxPreviewService;
use App\Services\Finance\BookingTaxChargePlan;
use App\Services\Finance\FolioNightGrossTaxAllocation;
use App\Services\Finance\FolioNightJournalPlan;
use App\Services\Finance\TaxSummaryReportService;
use PHPUnit\Framework\TestCase;

final class TaxFinancialLifecycleTest extends TestCase
{
    public function test_quote_allocation_journal_and_report_reconcile_across_tax_treatments(): void
    {
        foreach ([
            ['vat_standard', 'inclusive', 1200],
            ['vat_standard', 'exclusive', 1200],
            ['vat_zero', 'inclusive', 0],
            ['vat_exempt', 'inclusive', 0],
            ['non_vat', 'exclusive', 0],
        ] as [$classification, $mode, $bps]) {
            foreach ([101, 199, 250000, 300001] as $amount) {
                $date = '2026-12-01';
                $policy = (object) ['id' => 7, 'classification' => $classification,
                    'price_mode' => $mode, 'rate_bps' => $bps, 'effective_from' => $date,
                    'effective_until' => null];
                $quote = ['currency' => 'PHP', 'roomTypeId' => '2', 'ratePlanId' => '4',
                    'roomSubtotalMinor' => $amount, 'nights' => [$date], 'nightlyMinor' => $amount];
                $preview = (new BookingTaxPreviewService())->calculate([$date], $amount, [$policy]);
                $planner = new BookingTaxChargePlan();
                $plan = $planner->build($quote, $preview);
                $token = $planner->reviewToken(2, $quote, $plan);
                $planner->assertReviewed(2, $quote, $plan, $token);
                $line = $plan['roomNightCharges'][0];
                $entry = (object) ['id' => 11, 'hotel_id' => 2, 'reservation_record_id' => 3,
                    'folio_id' => 4, 'stay_date' => $date, 'amount_minor' => $line['amountMinor']];
                $proof = (object) ['hotel_id' => 2, 'reservation_record_id' => 3, 'folio_id' => 4,
                    'folio_entry_id' => 11, 'tax_policy_id' => 7, 'stay_date' => $date,
                    'classification' => $classification, 'price_mode' => $mode, 'rate_bps' => $bps,
                    'entered_minor' => $amount, 'base_minor' => $line['baseMinor'],
                    'tax_minor' => $line['taxMinor'], 'gross_minor' => $line['amountMinor'], 'review_token' => $token];
                $allocation = (new FolioNightGrossTaxAllocation())->calculate($entry, $policy, $proof);
                self::assertSame($line['amountMinor'], $allocation['payable_minor']);
                self::assertSame($line['baseMinor'], $allocation['room_revenue_minor']);
                self::assertSame($line['taxMinor'], $allocation['vat_minor']);
                $journal = (new FolioNightJournalPlan())->build($allocation['gross_minor'], 0,
                    $allocation['vat_minor'], $allocation['room_revenue_minor'], $allocation['payable_minor']);
                foreach ($journal as $lines) {
                    self::assertSame(array_sum(array_column($lines, 'debit_minor')), array_sum(array_column($lines, 'credit_minor')));
                }
                $vat = array_sum(array_column($journal['vat'], 'credit_minor'));
                $net = array_sum(array_column($journal['earned'], 'credit_minor'));
                self::assertSame($allocation['gross_minor'], $net + $vat);
                $report = (new TaxSummaryReportService())->summarize([
                    (object) ['classification' => $classification, 'night_count' => 1,
                        'gross' => $line['amountMinor'], 'credits' => 0, 'net' => $net,
                        'vat' => $vat, 'payable' => $line['amountMinor']],
                ], $vat === 0 ? [] : [(object) ['business_date' => $date, 'source_type' => 'vat_liability',
                    'credits' => $vat, 'debits' => 0, 'journal_count' => 1]], 0);
                self::assertSame($vat, $report['liability']['closingMinor']);
                self::assertSame($net, $report['originalAssessments']['netMinor']);
            }
        }
    }
}
