<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\BookingTaxChargePlan;
use App\Services\Finance\BookingTaxPreviewService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookingTaxChargePlanTest extends TestCase
{
    private function quote(): array
    {
        return ['currency' => 'PHP', 'roomTypeId' => '2', 'ratePlanId' => '4',
            'roomSubtotalMinor' => 500000, 'nightlyMinor' => 250000,
            'nights' => ['2026-12-01', '2026-12-02']];
    }

    private function preview(array $quote, string $mode, string $classification = 'vat_standard', int $bps = 1200): array
    {
        return (new BookingTaxPreviewService())->calculate($quote['nights'], $quote['nightlyMinor'], [
            (object) ['id' => 7, 'classification' => $classification, 'price_mode' => $mode,
                'rate_bps' => $bps, 'effective_from' => '2026-12-01', 'effective_until' => null],
        ]);
    }

    public function test_inclusive_amount_is_not_charged_vat_twice(): void
    {
        $quote = $this->quote();
        $plan = (new BookingTaxChargePlan())->build($quote, $this->preview($quote, 'inclusive'));
        self::assertSame(500000, $plan['grossMinor']);
        self::assertSame(0, $plan['additionalChargeMinor']);
        self::assertSame(53572, $plan['vatMinor']);
        self::assertSame([250000, 250000], array_column($plan['roomNightCharges'], 'amountMinor'));
    }

    public function test_exclusive_amount_includes_vat_once(): void
    {
        $quote = $this->quote();
        $plan = (new BookingTaxChargePlan())->build($quote, $this->preview($quote, 'exclusive'));
        self::assertSame(560000, $plan['grossMinor']);
        self::assertSame(60000, $plan['additionalChargeMinor']);
        self::assertSame([280000, 280000], array_column($plan['roomNightCharges'], 'amountMinor'));
    }

    public function test_non_vat_does_not_increase_the_charge(): void
    {
        $quote = $this->quote();
        $plan = (new BookingTaxChargePlan())->build($quote, $this->preview($quote, 'exclusive', 'non_vat', 0));
        self::assertSame(500000, $plan['grossMinor']);
        self::assertSame(0, $plan['vatMinor']);
    }

    public function test_missing_policy_blocks_charge_planning(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BookingTaxChargePlan())->build($this->quote(), ['status' => 'unavailable', 'reason' => 'missing_policy']);
    }

    public function test_inconsistent_tax_amount_blocks_charge_planning(): void
    {
        $quote = $this->quote();
        $preview = $this->preview($quote, 'inclusive');
        $preview['nights'][0]['taxMinor']++;
        $this->expectException(InvalidArgumentException::class);
        (new BookingTaxChargePlan())->build($quote, $preview);
    }

    public function test_review_token_is_tenant_and_price_specific(): void
    {
        $quote = $this->quote();
        $planner = new BookingTaxChargePlan();
        $plan = $planner->build($quote, $this->preview($quote, 'exclusive'));
        $token = $planner->reviewToken(2, $quote, $plan);
        $planner->assertReviewed(2, $quote, $plan, $token);
        self::assertNotSame($token, $planner->reviewToken(3, $quote, $plan));
        $changed = $planner->build($quote, $this->preview($quote, 'inclusive'));
        $this->expectException(InvalidArgumentException::class);
        $planner->assertReviewed(2, $quote, $changed, $token);
    }
}
