<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Finance\GroupRoomTaxSummary;
use PHPUnit\Framework\TestCase;

final class GroupRoomTaxSummaryTest extends TestCase
{
    private function line(int $id, int $net, int $vat): object
    {
        return (object) ['folio_entry_id' => $id, 'base_minor' => $net,
            'tax_minor' => $vat, 'gross_minor' => $net + $vat];
    }

    public function test_mixed_nightly_tax_treatments_reconcile_once(): void
    {
        $result = GroupRoomTaxSummary::summarize([
            $this->line(11, 250000, 30000),
            $this->line(12, 223214, 26786),
            $this->line(13, 200000, 0),
        ], 3, 730000);
        self::assertSame(['status' => 'recorded', 'grossMinor' => 730000,
            'netMinor' => 673214, 'vatMinor' => 56786, 'nightCount' => 3], $result);
    }

    public function test_missing_evidence_is_not_zero_vat(): void
    {
        self::assertSame(['status' => 'requires_review'],
            GroupRoomTaxSummary::summarize([$this->line(11, 250000, 30000)], 2, 560000));
    }

    public function test_duplicate_entry_cannot_be_counted_twice(): void
    {
        $line = $this->line(11, 250000, 30000);
        self::assertSame(['status' => 'requires_review'], GroupRoomTaxSummary::summarize([$line, $line], 2, 560000));
    }

    public function test_gross_room_subtotal_must_reconcile(): void
    {
        self::assertSame(['status' => 'requires_review'],
            GroupRoomTaxSummary::summarize([$this->line(11, 250000, 30000)], 1, 250000));
    }

    public function test_non_vat_evidence_is_a_valid_recorded_breakdown(): void
    {
        self::assertSame(['status' => 'recorded', 'grossMinor' => 250000,
            'netMinor' => 250000, 'vatMinor' => 0, 'nightCount' => 1],
            GroupRoomTaxSummary::summarize([$this->line(11, 250000, 0)], 1, 250000));
    }
}
