<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Read-only preview. Never changes booking prices, folios or journals. */
final class BookingTaxPreviewService
{
    public function preview(int $hotelId, array $quote): array
    {
        $unavailable = ['status' => 'unavailable', 'previewOnly' => true, 'reason' => 'unsupported_quote'];
        if (($quote['currency'] ?? null) !== 'PHP' || empty($quote['nights'])) {
            return $unavailable;
        }
        $dates = $quote['nights'];
        $policies = DB::table('financial_tax_policies')->where('hotel_id', $hotelId)
            ->where('status', 'approved')->where('effective_from', '<=', max($dates))
            ->where(function ($q) use ($dates): void {
                $q->whereNull('effective_until')->orWhere('effective_until', '>=', min($dates));
            })->get();
        return $this->calculate($dates, (int) $quote['nightlyMinor'], $policies);
    }

    public function calculate(array $dates, int $nightlyMinor, iterable $policies): array
    {
        $rows = [];
        $base = $tax = $total = 0;
        $calculator = new PhilippineTaxCalculator();
        foreach ($dates as $date) {
            $matches = [];
            foreach ($policies as $policy) {
                if ($policy->effective_from <= $date && ($policy->effective_until === null || $policy->effective_until >= $date)) {
                    $matches[] = $policy;
                }
            }
            if (count($matches) !== 1) {
                return ['status' => 'unavailable', 'previewOnly' => true,
                    'reason' => count($matches) === 0 ? 'missing_policy' : 'overlapping_policies', 'date' => $date];
            }
            $policy = $matches[0];
            try {
                $line = $calculator->calculate($nightlyMinor, $policy->classification, $policy->price_mode, (int) $policy->rate_bps);
            } catch (InvalidArgumentException) {
                return ['status' => 'unavailable', 'previewOnly' => true, 'reason' => 'invalid_policy_or_amount', 'date' => $date];
            }
            $rows[] = ['date' => $date, 'policyId' => (string) $policy->id,
                'priceMode' => $line['price_mode'], 'rateBps' => $line['rate_bps'],
                'baseMinor' => $line['base_minor'], 'taxMinor' => $line['tax_minor'], 'totalMinor' => $line['total_minor']];
            $base += $line['base_minor'];
            $tax += $line['tax_minor'];
            $total += $line['total_minor'];
        }
        return ['status' => 'available', 'previewOnly' => true, 'currency' => 'PHP',
            'baseMinor' => $base, 'taxMinor' => $tax, 'totalMinor' => $total, 'nights' => $rows];
    }
}
