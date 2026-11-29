<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\StayPeriod;
use InvalidArgumentException;

/** Pure delta plan; retained charges are never repriced. No financial writes. */
final class TaxAwareAmendmentPlan
{
    public function addedQuote(StayPeriod $old, array $quote): array
    {
        $rates = $quote['nightlyRates'] ?? array_map(
            fn ($date) => ['date' => $date, 'amountMinor' => $quote['nightlyMinor'], 'source' => 'base', 'ruleId' => null],
            $quote['nights']
        );
        $added = array_values(array_filter($rates, fn ($rate) => !$old->containsNight($rate['date'])));
        return array_replace($quote, ['nights' => array_column($added, 'date'), 'nightlyRates' => $added,
            'roomSubtotalMinor' => array_sum(array_column($added, 'amountMinor'))]);
    }

    public function build(StayPeriod $old, StayPeriod $new, iterable $entries, iterable $evidenceRows, array $addedCharges): array
    {
        $evidence = [];
        foreach ($evidenceRows as $row) {
            if (isset($evidence[(string) $row->folio_entry_id])) throw new InvalidArgumentException('Duplicate tax evidence.');
            $evidence[(string) $row->folio_entry_id] = $row;
        }
        $retained = $removed = $added = [];
        $seen = [];
        $allocation = new FolioNightGrossTaxAllocation();
        foreach ($entries as $entry) {
            $date = $entry->stay_date;
            if (!$old->containsNight($date) || isset($seen[$date])) throw new InvalidArgumentException('Original room nights do not match the booking.');
            $seen[$date] = true;
            $proof = $evidence[(string) $entry->id] ?? null;
            if ($proof === null) throw new InvalidArgumentException('An original room night lacks gross tax evidence.');
            $policy = (object) ['id' => $proof->tax_policy_id, 'classification' => $proof->classification,
                'price_mode' => $proof->price_mode, 'rate_bps' => $proof->rate_bps];
            $verified = $allocation->calculate($entry, $policy, $proof);
            $line = ['entryId' => (string) $entry->id, 'date' => $date, 'policyId' => (string) $proof->tax_policy_id,
                'classification' => $proof->classification, 'priceMode' => $proof->price_mode, 'rateBps' => (int) $proof->rate_bps,
                'enteredMinor' => (int) $proof->entered_minor, 'baseMinor' => $verified['room_revenue_minor'],
                'taxMinor' => $verified['vat_minor'], 'amountMinor' => $verified['gross_minor']];
            if ($new->containsNight($date)) $retained[] = $line;
            else $removed[] = $line;
        }
        if (count($seen) !== $old->nights()) throw new InvalidArgumentException('Original nightly charges are incomplete.');
        $addedDates = [];
        foreach ($addedCharges as $line) {
            $date = $line['date'];
            if (!$new->containsNight($date) || $old->containsNight($date) || isset($addedDates[$date])
                || $line['amountMinor'] < 1 || $line['amountMinor'] > 1000000000000
                || $line['baseMinor'] + $line['taxMinor'] !== $line['amountMinor']) {
                throw new InvalidArgumentException('Added nightly charges do not reconcile.');
            }
            $addedDates[$date] = true;
            $added[] = $line;
        }
        if (count($retained) + count($added) !== $new->nights()) throw new InvalidArgumentException('Proposed nightly charges are incomplete.');
        $sum = static fn (array $lines, string $key): int => array_sum(array_column($lines, $key));
        $before = [...$retained, ...$removed];
        $after = [...$retained, ...$added];
        usort($after, fn ($a, $b) => strcmp($a['date'], $b['date']));
        return [
            'retained' => $retained, 'removed' => $removed, 'added' => $added,
            'originalGrossMinor' => $sum($before, 'amountMinor'),
            'proposedGrossMinor' => $sum($after, 'amountMinor'),
            'removedGrossMinor' => $sum($removed, 'amountMinor'),
            'addedGrossMinor' => $sum($added, 'amountMinor'),
            'proposedNetMinor' => $sum($after, 'baseMinor'),
            'proposedVatMinor' => $sum($after, 'taxMinor'),
            'nightlyRates' => array_map(fn ($line) => ['date' => $line['date'], 'amountMinor' => $line['amountMinor'],
                'source' => isset($line['entryId']) ? 'original_retained' : 'tax_aware_added'], $after),
        ];
    }
}
