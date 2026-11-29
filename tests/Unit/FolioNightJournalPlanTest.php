<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\FolioNightJournalPlan;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FolioNightJournalPlanTest extends TestCase
{
    public function test_exclusive_gross_charge_recognizes_net_only(): void
    {
        $plan = (new FolioNightJournalPlan())->build(280000, 0, 30000, 250000, 280000);
        self::assertSame(280000, $plan['source'][0]['debit_minor']);
        self::assertSame('VAT_PAYABLE', $plan['vat'][1]['account_code']);
        self::assertSame(30000, $plan['vat'][1]['credit_minor']);
        self::assertSame(250000, $plan['earned'][1]['credit_minor']);
        self::assertSame([], $plan['benefit']);
    }

    public function test_inclusive_gross_charge_preserves_centavo_allocation(): void
    {
        $plan = (new FolioNightJournalPlan())->build(250000, 0, 26786, 223214, 250000);
        self::assertSame(26786, $plan['vat'][1]['credit_minor']);
        self::assertSame(223214, $plan['earned'][1]['credit_minor']);
    }

    public function test_zero_vat_never_creates_a_zero_amount_journal(): void
    {
        $plan = (new FolioNightJournalPlan())->build(250000, 0, 0, 250000, 250000);
        self::assertSame([], $plan['vat']);
        self::assertSame(250000, $plan['earned'][1]['credit_minor']);
    }

    public function test_benefit_credit_reconciles_with_payable(): void
    {
        $plan = (new FolioNightJournalPlan())->build(280000, 80000, 0, 200000, 200000);
        self::assertSame(80000, $plan['benefit'][1]['credit_minor']);
        self::assertSame(200000, $plan['earned'][1]['credit_minor']);
    }

    public function test_double_counted_vat_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FolioNightJournalPlan())->build(280000, 0, 30000, 280000, 280000);
    }
}
