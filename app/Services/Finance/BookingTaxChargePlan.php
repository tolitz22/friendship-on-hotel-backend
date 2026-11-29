<?php

declare(strict_types=1);

namespace App\Services\Finance;

use InvalidArgumentException;

/**
 * Pure charge planning for a future controlled booking write path.
 * One gross room_night per date, never an additional duplicate VAT charge.
 * Not a tax assessment or journal posting.
 */
final class BookingTaxChargePlan
{
    public function build(array $quote, array $preview): array
    {
        if (($quote['currency'] ?? null) !== 'PHP'
            || ($preview['currency'] ?? null) !== 'PHP'
            || ($preview['status'] ?? null) !== 'available'
            || ($preview['previewOnly'] ?? null) !== true) {
            throw new InvalidArgumentException('An approved tax policy for every room night is required.');
        }

        $rates = $quote['nightlyRates'] ?? array_map(
            fn ($date) => ['date' => $date, 'amountMinor' => $quote['nightlyMinor']],
            $quote['nights'] ?? []
        );
        $taxNights = $preview['nights'] ?? [];
        if ($rates === [] || count($rates) !== count($taxNights)) {
            throw new InvalidArgumentException('Tax estimate does not cover the quoted stay.');
        }

        $charges = [];
        $entered = $net = $vat = $gross = 0;
        $dates = [];
        $calculator = new PhilippineTaxCalculator();
        foreach ($rates as $index => $rate) {
            $line = $taxNights[$index];
            $date = $rate['date'];
            $amount = $rate['amountMinor'];
            if (!is_int($amount) || $amount < 0 || isset($dates[$date])
                || ($line['date'] ?? null) !== $date
                || ($line['enteredMinor'] ?? null) !== $amount
                || !preg_match('/^[1-9][0-9]*$/D', (string) ($line['policyId'] ?? ''))) {
                throw new InvalidArgumentException('Tax estimate does not match the original nightly rate.');
            }
            $dates[$date] = true;
            $classification = $line['classification'] ?? '';
            $mode = $line['priceMode'] ?? '';
            $rateBps = $line['rateBps'] ?? null;
            if (!is_int($rateBps)) throw new InvalidArgumentException('Invalid tax rate.');
            $computed = $calculator->calculate($amount, $classification, $mode, $rateBps);
            if (($line['baseMinor'] ?? null) !== $computed['base_minor']
                || ($line['taxMinor'] ?? null) !== $computed['tax_minor']
                || ($line['totalMinor'] ?? null) !== $computed['total_minor']) {
                throw new InvalidArgumentException('Nightly tax calculation does not reconcile.');
            }
            $charges[] = [
                'date' => $date,
                'policyId' => (string) $line['policyId'],
                'classification' => $classification,
                'priceMode' => $mode,
                'rateBps' => $rateBps,
                'enteredMinor' => $amount,
                'baseMinor' => $computed['base_minor'],
                'taxMinor' => $computed['tax_minor'],
                'amountMinor' => $computed['total_minor'],
            ];
            $entered += $amount;
            $net += $computed['base_minor'];
            $vat += $computed['tax_minor'];
            $gross += $computed['total_minor'];
        }
        if ($entered !== ($quote['roomSubtotalMinor'] ?? null)
            || $net !== ($preview['baseMinor'] ?? null)
            || $vat !== ($preview['taxMinor'] ?? null)
            || $gross !== ($preview['totalMinor'] ?? null)
            || $net + $vat !== $gross) {
            throw new InvalidArgumentException('Tax totals do not reconcile with quoted room charges.');
        }

        $plan = ['currency' => 'PHP', 'originalRoomSubtotalMinor' => $entered,
            'netMinor' => $net, 'vatMinor' => $vat, 'grossMinor' => $gross,
            'additionalChargeMinor' => $gross - $entered, 'roomNightCharges' => $charges];
        return $plan;
    }

    public function reviewToken(int $hotelId, array $quote, array $plan): string
    {
        // Include tenant, rate plan, all nightly dates, amounts and policies.
        return hash('sha256', json_encode([
            'version' => 1, 'hotelId' => $hotelId,
            'ratePlanId' => (string) $quote['ratePlanId'],
            'roomTypeId' => (string) $quote['roomTypeId'],
            'dynamicQuoteToken' => $quote['quoteToken'] ?? null, 'plan' => $plan,
        ], JSON_THROW_ON_ERROR));
    }

    public function assertReviewed(int $hotelId, array $quote, array $plan, string $acceptedToken): void
    {
        if (!hash_equals($this->reviewToken($hotelId, $quote, $plan), $acceptedToken)) {
            throw new InvalidArgumentException('The reviewed tax-inclusive total changed. Review the new quote.');
        }
    }
}
