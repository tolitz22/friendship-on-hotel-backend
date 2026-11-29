<?php

declare(strict_types=1);

namespace App\Services\Finance;

use InvalidArgumentException;

/** Integer-centavo journal plan shared by approval and journal verification. */
final class FolioNightJournalPlan
{
    public function build(int $gross, int $credit, int $vat, int $net, int $payable): array
    {
        if ($gross < 1 || $gross > 1000000000000 || min($credit, $vat, $net, $payable) < 0
            || max($credit, $vat, $net, $payable) > $gross
            || $credit + $payable !== $gross || $vat + $net !== $payable) {
            throw new InvalidArgumentException('Room-night journal amounts do not reconcile.');
        }
        $pair = static fn (string $debit, string $credit, int $amount): array => [
            ['account_code' => $debit, 'debit_minor' => $amount, 'credit_minor' => 0],
            ['account_code' => $credit, 'debit_minor' => 0, 'credit_minor' => $amount],
        ];
        return [
            'source' => $pair('AR', 'DEFERRED_ROOM_REV', $gross),
            'benefit' => $credit > 0 ? $pair('DEFERRED_ROOM_REV', 'AR', $credit) : [],
            'vat' => $vat > 0 ? $pair('DEFERRED_ROOM_REV', 'VAT_PAYABLE', $vat) : [],
            'earned' => $net > 0 ? $pair('DEFERRED_ROOM_REV', 'ROOM_REV', $net) : [],
        ];
    }
}
