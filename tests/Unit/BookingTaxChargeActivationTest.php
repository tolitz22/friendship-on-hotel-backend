<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\BookingTaxChargeActivation;
use PHPUnit\Framework\TestCase;

final class BookingTaxChargeActivationTest extends TestCase
{
    public function test_activation_requires_both_switch_and_explicit_hotel(): void
    {
        self::assertFalse(BookingTaxChargeActivation::allowed(2, false, '2'));
        self::assertFalse(BookingTaxChargeActivation::allowed(2, true, ''));
        self::assertFalse(BookingTaxChargeActivation::allowed(2, true, 'all'));
        self::assertFalse(BookingTaxChargeActivation::allowed(2, true, '12,20'));
        self::assertTrue(BookingTaxChargeActivation::allowed(2, true, ' 2, 5 '));
    }

    public function test_unsupported_gross_amounts_cannot_be_activated(): void
    {
        $service = new BookingTaxChargeActivation();
        self::assertTrue($service->supported(['roomNightCharges' => [['amountMinor' => 280000]]]));
        self::assertFalse($service->supported(['roomNightCharges' => [['amountMinor' => 0]]]));
        self::assertFalse($service->supported(['roomNightCharges' => [['amountMinor' => 1000000000001]]]));
    }
}
