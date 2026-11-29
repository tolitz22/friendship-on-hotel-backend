<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\BookingTaxPreviewService;
use PHPUnit\Framework\TestCase;

final class BookingTaxPreviewServiceTest extends TestCase
{
    private function policy(string $mode = 'inclusive', string $from = '2026-12-01', ?string $until = null, string $classification = 'vat_standard', int $rate = 1200): object
    {
        return (object) ['id' => 1, 'price_mode' => $mode, 'effective_from' => $from,
            'effective_until' => $until, 'classification' => $classification, 'rate_bps' => $rate];
    }

    public function test_inclusive_tax_preserves_total_and_rounds_each_night(): void
    {
        $result = (new BookingTaxPreviewService())->calculate(['2026-12-01','2026-12-02'], 250000, [$this->policy()]);
        self::assertSame('available', $result['status']);
        self::assertSame(446428, $result['baseMinor']);
        self::assertSame(53572, $result['taxMinor']);
        self::assertSame(500000, $result['totalMinor']);
    }

    public function test_exclusive_tax_is_added(): void
    {
        $result = (new BookingTaxPreviewService())->calculate(['2026-12-01'], 250000, [$this->policy('exclusive')]);
        self::assertSame(30000, $result['taxMinor']);
        self::assertSame(280000, $result['totalMinor']);
    }

    public function test_missing_or_overlapping_policy_blocks_entire_preview(): void
    {
        $service = new BookingTaxPreviewService();
        self::assertSame('missing_policy', $service->calculate(['2026-12-01','2026-12-02'], 250000, [$this->policy('inclusive','2026-12-01','2026-12-01')])['reason']);
        self::assertSame('overlapping_policies', $service->calculate(['2026-12-01'], 250000, [$this->policy(),$this->policy()])['reason']);
    }

    public function test_non_vat_and_effective_date_transition(): void
    {
        $result = (new BookingTaxPreviewService())->calculate(['2026-12-01','2026-12-02'], 250000, [
            $this->policy('inclusive','2026-12-01','2026-12-01','non_vat',0),
            $this->policy('exclusive','2026-12-02'),
        ]);
        self::assertSame(30000, $result['taxMinor']);
        self::assertSame(530000, $result['totalMinor']);
        self::assertTrue($result['previewOnly']);
    }
    public function test_invalid_or_duplicate_nights_are_rejected(): void
    {
        $service = new BookingTaxPreviewService();
        foreach ([
            [['date' => '2026-12-01', 'amountMinor' => 250000], ['date' => '2026-12-01', 'amountMinor' => 250000]],
            [['date' => '2026-12-01', 'amountMinor' => 250000.5]],
            [['date' => '2026-12-01', 'amountMinor' => '250000']],
            [['date' => '2026-12-32', 'amountMinor' => 250000]],
        ] as $rates) {
            self::assertSame('invalid_policy_or_amount', $service->calculateRates($rates, [$this->policy()])['reason']);
        }
    }

    public function test_dynamic_rates_are_calculated_per_night(): void
    {
        $result = (new BookingTaxPreviewService())->calculateRates([
            ['date' => '2026-12-01', 'amountMinor' => 250000],
            ['date' => '2026-12-02', 'amountMinor' => 300000],
        ], [$this->policy('exclusive')]);
        self::assertSame(550000, $result['baseMinor']);
        self::assertSame(66000, $result['taxMinor']);
        self::assertSame(616000, $result['totalMinor']);
        self::assertSame(36000, $result['nights'][1]['taxMinor']);
    }
}
