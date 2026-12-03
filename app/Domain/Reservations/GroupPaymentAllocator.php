<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Deterministic allocation of a single receipt to outstanding room folios. */
final class GroupPaymentAllocator
{
    /**
     * @param array<int, int> $balances Booking IDs mapped to collectible minor units.
     * @return array<int, int>
     */
    public function allocate(array $balances, int $amount): array
    {
        if ($amount <= 0 || $amount > array_sum(array_map(static fn (int $due): int => max(0, $due), $balances))) {
            throw new HttpException(422, 'Payment must be positive and cannot exceed the outstanding room balances.');
        }

        ksort($balances, SORT_NUMERIC);
        $allocations = [];
        foreach ($balances as $bookingId => $due) {
            $part = min($amount, max(0, $due));
            if ($part > 0) {
                $allocations[$bookingId] = $part;
                $amount -= $part;
            }
            if ($amount === 0) {
                break;
            }
        }

        return $allocations;
    }
}
