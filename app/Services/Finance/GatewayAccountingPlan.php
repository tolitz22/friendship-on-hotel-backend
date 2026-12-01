<?php

declare(strict_types=1);

namespace App\Services\Finance;

use InvalidArgumentException;

/** Pure integer accounting plan. Never posts to the real financial ledger. */
final class GatewayAccountingPlan
{
    public const MAX_MINOR = 100000000000;

    public static function validate(int $gross, int $fee, int $net): void
    {
        if ($gross < 1 || $gross > self::MAX_MINOR || $fee < 0 || $net < 0 || $fee > $gross || $net !== $gross - $fee) {
            throw new InvalidArgumentException('Gross, fees and net must reconcile exactly.');
        }
    }

    private static function line(string $account, int $debit, int $credit): array
    {
        return ['accountCode' => $account, 'debitMinor' => $debit, 'creditMinor' => $credit];
    }

    public static function receipt(int $gross, int $fee, int $net): array
    {
        self::validate($gross, $fee, $net);
        // A successful payment alone does not establish a confirmed booking.
        return array_values(array_filter([
            self::line('gateway_clearing', $net, 0),
            self::line('gateway_processing_fee_expense', $fee, 0),
            self::line('unapplied_gateway_receipts', 0, $gross),
        ], fn (array $line): bool => $line['debitMinor'] + $line['creditMinor'] > 0));
    }

    public static function allocate(int $gross, int $roomTotal): array
    {
        if ($gross < 1 || $gross > self::MAX_MINOR || $roomTotal < $gross || $roomTotal > self::MAX_MINOR) {
            throw new InvalidArgumentException('Advance must fit the reviewed room balance.');
        }
        return [
            'roomTotalMinor' => $roomTotal, 'advanceMinor' => $gross, 'remainingRoomMinor' => $roomTotal - $gross,
            'lines' => [
                self::line('unapplied_gateway_receipts', $gross, 0),
                self::line('guest_deposit_liability', 0, $gross),
            ],
        ];
    }

    public static function payout(int $net): array
    {
        if ($net < 1 || $net > self::MAX_MINOR) throw new InvalidArgumentException('Positive reconciled payout required.');
        return [self::line('hotel_bank', $net, 0), self::line('gateway_clearing', 0, $net)];
    }
}
