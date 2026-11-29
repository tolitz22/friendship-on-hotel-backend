<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Reservations\StayPeriod;
use App\Services\Finance\TaxAwareAmendmentPlan;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TaxAwareAmendmentPlanTest extends TestCase
{
    private function original(): array
    {
        $entries = $proof = [];
        foreach (['2026-12-01', '2026-12-02'] as $i => $date) {
            $id = 11 + $i;
            $entries[] = (object) ['id' => $id, 'hotel_id' => 2, 'reservation_record_id' => 3,
                'folio_id' => 4, 'stay_date' => $date, 'amount_minor' => 280000];
            $proof[] = (object) ['hotel_id' => 2, 'reservation_record_id' => 3, 'folio_id' => 4,
                'folio_entry_id' => $id, 'tax_policy_id' => 7, 'stay_date' => $date,
                'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200,
                'entered_minor' => 250000, 'base_minor' => 250000, 'tax_minor' => 30000,
                'gross_minor' => 280000, 'review_token' => str_repeat('a', 64)];
        }
        return [$entries, $proof];
    }

    private function added(): array
    {
        return ['date' => '2026-12-03', 'policyId' => '8', 'classification' => 'non_vat',
            'priceMode' => 'inclusive', 'rateBps' => 0, 'enteredMinor' => 300000,
            'baseMinor' => 300000, 'taxMinor' => 0, 'amountMinor' => 300000];
    }

    public function test_shift_retains_historical_tax_and_only_prices_added_night(): void
    {
        [$entries, $proof] = $this->original();
        $result = (new TaxAwareAmendmentPlan())->build(new StayPeriod('2026-12-01','2026-12-03'),
            new StayPeriod('2026-12-02','2026-12-04'), $entries, $proof, [$this->added()]);
        self::assertSame('12', $result['retained'][0]['entryId']);
        self::assertSame('7', $result['retained'][0]['policyId']);
        self::assertSame('11', $result['removed'][0]['entryId']);
        self::assertSame(560000, $result['originalGrossMinor']);
        self::assertSame(580000, $result['proposedGrossMinor']);
        self::assertSame(550000, $result['proposedNetMinor']);
        self::assertSame(30000, $result['proposedVatMinor']);
    }

    public function test_shortening_needs_no_new_tax_policy(): void
    {
        [$entries, $proof] = $this->original();
        $result = (new TaxAwareAmendmentPlan())->build(new StayPeriod('2026-12-01','2026-12-03'),
            new StayPeriod('2026-12-01','2026-12-02'), $entries, $proof, []);
        self::assertSame(280000, $result['proposedGrossMinor']);
        self::assertSame(280000, $result['removedGrossMinor']);
        self::assertSame(0, $result['addedGrossMinor']);
    }

    public function test_lengthening_preserves_all_existing_nights(): void
    {
        [$entries, $proof] = $this->original();
        $result = (new TaxAwareAmendmentPlan())->build(new StayPeriod('2026-12-01','2026-12-03'),
            new StayPeriod('2026-12-01','2026-12-04'), $entries, $proof, [$this->added()]);
        self::assertSame(860000, $result['proposedGrossMinor']);
        self::assertSame(0, $result['removedGrossMinor']);
        self::assertCount(2, $result['retained']);
    }

    public function test_missing_original_evidence_blocks_preview(): void
    {
        [$entries, $proof] = $this->original();
        $this->expectException(InvalidArgumentException::class);
        (new TaxAwareAmendmentPlan())->build(new StayPeriod('2026-12-01','2026-12-03'),
            new StayPeriod('2026-12-01','2026-12-02'), $entries, [$proof[0]], []);
    }

    public function test_only_added_dates_are_sent_for_current_tax_calculation(): void
    {
        $quote = ['currency' => 'PHP', 'nights' => ['2026-12-02','2026-12-03'],
            'nightlyMinor' => 300000, 'roomSubtotalMinor' => 600000];
        $filtered = (new TaxAwareAmendmentPlan())->addedQuote(new StayPeriod('2026-12-01','2026-12-03'), $quote);
        self::assertSame(['2026-12-03'], $filtered['nights']);
        self::assertSame(300000, $filtered['roomSubtotalMinor']);
    }
}
