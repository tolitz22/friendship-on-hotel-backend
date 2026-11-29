<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\FolioNightGrossTaxAllocation;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FolioNightGrossTaxAllocationTest extends TestCase
{
    private function entry(int $gross = 280000): object
    {
        return (object) ['id' => 11, 'hotel_id' => 2, 'reservation_record_id' => 3,
            'folio_id' => 4, 'stay_date' => '2026-12-01', 'amount_minor' => $gross];
    }

    private function policy(string $mode = 'exclusive'): object
    {
        return (object) ['id' => 7, 'classification' => 'vat_standard', 'price_mode' => $mode, 'rate_bps' => 1200];
    }

    private function evidence(): object
    {
        return (object) ['hotel_id' => 2, 'reservation_record_id' => 3, 'folio_id' => 4,
            'folio_entry_id' => 11, 'tax_policy_id' => 7, 'stay_date' => '2026-12-01',
            'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200,
            'entered_minor' => 250000, 'base_minor' => 250000, 'tax_minor' => 30000,
            'gross_minor' => 280000, 'review_token' => str_repeat('a', 64)];
    }

    public function test_verified_exclusive_amount_is_not_grossed_up_again(): void
    {
        $result = (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $this->policy(), $this->evidence());
        self::assertSame(280000, $result['payable_minor']);
        self::assertSame(250000, $result['room_revenue_minor']);
        self::assertSame(30000, $result['vat_minor']);
        self::assertSame(0, $result['folio_credit_minor']);
    }

    public function test_legacy_inclusive_allocation_remains_unchanged(): void
    {
        $result = (new FolioNightGrossTaxAllocation())->calculate($this->entry(250000), $this->policy('inclusive'), null);
        self::assertSame(223214, $result['room_revenue_minor']);
        self::assertSame(26786, $result['vat_minor']);
        self::assertSame(250000, $result['payable_minor']);
    }

    public function test_legacy_exclusive_is_rejected_without_recorded_evidence(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $this->policy(), null);
    }

    public function test_cross_hotel_evidence_is_rejected(): void
    {
        $evidence = $this->evidence();
        $evidence->hotel_id = 99;
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $this->policy(), $evidence);
    }

    public function test_changed_policy_is_rejected(): void
    {
        $policy = $this->policy();
        $policy->rate_bps = 1500;
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $policy, $this->evidence());
    }

    public function test_tampered_split_is_rejected_even_if_it_reconciles(): void
    {
        $evidence = $this->evidence();
        $evidence->tax_minor++;
        $evidence->base_minor--;
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $this->policy(), $evidence);
    }

    public function test_wrong_folio_amount_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(250000), $this->policy(), $this->evidence());
    }

    public function test_exclusive_statutory_benefit_requires_separate_workflow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightGrossTaxAllocation())->calculate($this->entry(), $this->policy(), $this->evidence(), 'senior', 280000);
    }
}
