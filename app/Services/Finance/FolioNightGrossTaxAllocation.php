<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Distinguishes legacy room-night amounts from verified gross charges.
 * Preview snapshots are NOT evidence that a gross charge was recorded.
 */
final class FolioNightGrossTaxAllocation
{
    public function forEntry(object $entry, object $policy, string $benefitKind, int $eligibleGrossMinor): array
    {
        $evidence = Schema::hasTable('folio_night_tax_charge_evidence')
            ? DB::table('folio_night_tax_charge_evidence')
                ->where('hotel_id', $entry->hotel_id)
                ->where('folio_entry_id', $entry->id)->first()
            : null;

        return $this->calculate($entry, $policy, $evidence, $benefitKind, $eligibleGrossMinor);
    }

    public function calculate(object $entry, object $policy, ?object $evidence,
        string $benefitKind = 'none', int $eligibleGrossMinor = 0): array
    {
        $gross = (int) $entry->amount_minor;
        $legacy = new FolioNightTaxAllocation();
        if ($evidence === null) {
            // Exclusive rates remain rejected for legacy entries: their gross
            // status cannot be inferred from a policy or a preview.
            return $legacy->calculate($gross, $policy->classification, $policy->price_mode,
                (int) $policy->rate_bps, $benefitKind, $eligibleGrossMinor);
        }

        if ($gross < 1 || $gross > 1000000000000
            || (int) $evidence->hotel_id !== (int) $entry->hotel_id
            || (int) $evidence->reservation_record_id !== (int) $entry->reservation_record_id
            || (int) $evidence->folio_id !== (int) $entry->folio_id
            || (int) $evidence->folio_entry_id !== (int) $entry->id
            || (int) $evidence->tax_policy_id !== (int) $policy->id
            || $evidence->stay_date !== $entry->stay_date
            || $evidence->classification !== $policy->classification
            || $evidence->price_mode !== $policy->price_mode
            || (int) $evidence->rate_bps !== (int) $policy->rate_bps
            || (int) $evidence->gross_minor !== $gross
            || !preg_match('/^[a-f0-9]{64}$/D', (string) $evidence->review_token)) {
            throw new InvalidArgumentException('Recorded gross tax charge evidence does not match this folio night and policy.');
        }

        $tax = (new PhilippineTaxCalculator())->calculate(
            (int) $evidence->entered_minor, $evidence->classification,
            $evidence->price_mode, (int) $evidence->rate_bps
        );
        if ($tax['total_minor'] !== $gross
            || $tax['base_minor'] !== (int) $evidence->base_minor
            || $tax['tax_minor'] !== (int) $evidence->tax_minor) {
            throw new InvalidArgumentException('Recorded gross tax charge does not reconcile.');
        }

        if ($evidence->price_mode === 'inclusive') {
            return $legacy->calculate($gross, $policy->classification, 'inclusive',
                (int) $policy->rate_bps, $benefitKind, $eligibleGrossMinor);
        }

        // Exclusive quotes were already grossed up at booking. Reversing that
        // amount through inclusive arithmetic may introduce a rounding centavo.
        // Preserve the original net/tax split. Statutory benefits on these
        // charges require a separate reviewed correction implementation.
        if ($benefitKind !== 'none' || $eligibleGrossMinor !== 0) {
            throw new InvalidArgumentException('Statutory benefits on exclusive-rate gross charges require a reviewed workflow.');
        }

        return [
            'gross_minor' => $gross, 'eligible_gross_minor' => 0,
            'benefit_kind' => 'none', 'statutory_discount_minor' => 0,
            'folio_credit_minor' => 0, 'vat_minor' => $tax['tax_minor'],
            'room_revenue_minor' => $tax['base_minor'], 'payable_minor' => $gross,
            'classification' => $tax['classification'], 'rate_bps' => $tax['rate_bps'],
        ];
    }
}
