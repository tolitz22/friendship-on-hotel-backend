<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\BookingTaxPreviewService;
use App\Services\Finance\BookingTaxSnapshotService;
use PHPUnit\Framework\TestCase;

final class BookingTaxSnapshotServiceTest extends TestCase
{
    private function quote(): array
    {
        return ['currency' => 'PHP', 'ratePlanId' => '4', 'roomSubtotalMinor' => 550000,
            'nightlyRates' => [
                ['date' => '2026-12-01', 'amountMinor' => 250000],
                ['date' => '2026-12-02', 'amountMinor' => 300000],
            ]];
    }

    public function test_snapshot_contains_original_rates_and_policy_details(): void
    {
        $quote = $this->quote();
        $policy = (object) ['id' => 7, 'classification' => 'vat_standard', 'price_mode' => 'exclusive',
            'rate_bps' => 1200, 'effective_from' => '2026-12-01', 'effective_until' => null];
        $preview = (new BookingTaxPreviewService())->calculateRates($quote['nightlyRates'], [$policy]);
        $payload = (new BookingTaxSnapshotService())->payload($quote, $preview);
        $policy->rate_bps = 1500;
        $quote['nightlyRates'][0]['amountMinor'] = 100;
        self::assertSame('original_booking', $payload['scope']);
        self::assertSame('not_posted', $payload['postingStatus']);
        self::assertSame(550000, $payload['originalRoomSubtotalMinor']);
        self::assertSame(250000, $payload['originalNightlyRates'][0]['amountMinor']);
        self::assertSame('7', $payload['taxEstimate']['nights'][0]['policyId']);
        self::assertSame('vat_standard', $payload['taxEstimate']['nights'][0]['classification']);
        self::assertSame(1200, $payload['taxEstimate']['nights'][0]['rateBps']);
        self::assertSame(66000, $payload['taxEstimate']['taxMinor']);
        self::assertSame(616000, $payload['taxEstimate']['totalMinor']);
    }

    public function test_missing_policy_is_not_recorded_as_zero_tax(): void
    {
        $quote = $this->quote();
        $preview = (new BookingTaxPreviewService())->calculateRates($quote['nightlyRates'], []);
        $payload = (new BookingTaxSnapshotService())->payload($quote, $preview);
        self::assertSame('unavailable', $payload['taxEstimate']['status']);
        self::assertSame('missing_policy', $payload['taxEstimate']['reason']);
        self::assertArrayNotHasKey('taxMinor', $payload['taxEstimate']);
        self::assertCount(2, $payload['originalNightlyRates']);
    }

    public function test_fixed_rate_snapshot_retains_each_night(): void
    {
        $quote = ['currency' => 'PHP', 'ratePlanId' => '4', 'roomSubtotalMinor' => 500000,
            'nightlyMinor' => 250000, 'nights' => ['2026-12-01', '2026-12-02']];
        $preview = (new BookingTaxPreviewService())->calculate($quote['nights'], 250000, []);
        $payload = (new BookingTaxSnapshotService())->payload($quote, $preview);
        self::assertSame([
            ['date' => '2026-12-01', 'amountMinor' => 250000],
            ['date' => '2026-12-02', 'amountMinor' => 250000],
        ], $payload['originalNightlyRates']);
    }
}
