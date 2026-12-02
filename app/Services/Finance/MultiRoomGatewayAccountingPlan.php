<?php

declare(strict_types=1);

namespace App\Services\Finance;

use InvalidArgumentException;

/** Pure proposal only. Never creates a receipt, folio payment, journal or refund. */
final class MultiRoomGatewayAccountingPlan
{
    public const MAX_CHECKOUT_MINOR = 100000000;

    public static function build(array $rooms, int $feeMinor): array
    {
        if (!array_is_list($rooms) || count($rooms) < 2 || count($rooms) > 4) {
            throw new InvalidArgumentException('Expected two to four ordered rooms.');
        }
        $gross = $charges = $security = $tax = 0;
        $allocations = [];
        foreach ($rooms as $i => $room) {
            foreach (['roomTotalMinor','taxMinor','advanceMinor','securityDepositMinor'] as $key) {
                if (!is_int($room[$key] ?? null) || $room[$key] < 0 || $room[$key] > self::MAX_CHECKOUT_MINOR) {
                    throw new InvalidArgumentException('Invalid room amount.');
                }
            }
            $total = $room['roomTotalMinor'];
            $advance = $room['advanceMinor'];
            if ($total === 0 || $advance > $total || $room['taxMinor'] > $total) {
                throw new InvalidArgumentException('Advance and tax must fit the reviewed room charges.');
            }
            $charges += $total;
            $gross += $advance;
            $security += $room['securityDepositMinor'];
            $tax += $room['taxMinor'];
            $allocations[] = ['position' => $i + 1, 'roomTotalMinor' => $total, 'taxMinor' => $room['taxMinor'],
                'advanceMinor' => $advance, 'securityDepositMinor' => $room['securityDepositMinor'],
                'dueAtHotelMinor' => $total - $advance + $room['securityDepositMinor'],
                'depositJournalLines' => $advance > 0 ? GatewayAccountingPlan::allocate($advance, $total)['lines'] : []];
        }
        if ($gross < 100 || $gross > self::MAX_CHECKOUT_MINOR || $charges + $security > GatewayAccountingPlan::MAX_MINOR) {
            throw new InvalidArgumentException('Combined online advance is outside the supported payment range.');
        }
        GatewayAccountingPlan::validate($gross, $feeMinor, $gross - $feeMinor);
        return ['currency' => 'PHP', 'roomTotalMinor' => $charges, 'taxMinor' => $tax,
            'advanceMinor' => $gross, 'securityDepositMinor' => $security, 'dueAtHotelMinor' => $charges - $gross + $security,
            'feeMinor' => $feeMinor, 'netMinor' => $gross - $feeMinor, 'allocations' => $allocations,
            'receiptJournalLines' => GatewayAccountingPlan::receipt($gross, $feeMinor, $gross - $feeMinor),
            'recovery' => ['unappliedReceiptMinor' => $gross, 'allocatedMinor' => 0,
                'roomBookingsCreated' => 0, 'requiresFinanceReview' => true]];
    }

    /**
     * Explicit principal per room, not a guessed prorated refund.
     * Prior refund and AR application amounts reduce the available liability.
     * Caller must independently establish entitlement and provider deductions.
     */
    public static function refund(array $plan, array $requests, int $feeMinor = 0): array
    {
        if (!array_is_list($requests) || $requests === [] || count($requests) > count($plan['allocations'])
            || $feeMinor < 0 || $feeMinor > self::MAX_CHECKOUT_MINOR) {
            throw new InvalidArgumentException('Invalid proposed refund.');
        }
        $seen = [];
        $gross = 0;
        $rows = [];
        foreach ($requests as $request) {
            $position = $request['position'] ?? null;
            if (!is_int($position) || $position < 1 || !isset($plan['allocations'][$position - 1]) || isset($seen[$position])) {
                throw new InvalidArgumentException('Each refund must identify a unique room.');
            }
            $seen[$position] = true;
            foreach (['refundMinor','previousRefundMinor','appliedMinor'] as $key) {
                if (!is_int($request[$key] ?? null) || $request[$key] < 0 || $request[$key] > self::MAX_CHECKOUT_MINOR) {
                    throw new InvalidArgumentException('Invalid refund amount.');
                }
            }
            $advance = $plan['allocations'][$position - 1]['advanceMinor'];
            $remaining = $advance - $request['previousRefundMinor'] - $request['appliedMinor'];
            $amount = $request['refundMinor'];
            if ($amount < 1 || $remaining < $amount) {
                throw new InvalidArgumentException('Refund exceeds the remaining unapplied room deposit.');
            }
            $gross += $amount;
            $rows[] = ['position' => $position, 'refundMinor' => $amount, 'remainingDepositMinor' => $remaining - $amount];
        }
        if ($gross + $feeMinor > GatewayAccountingPlan::MAX_MINOR) {
            throw new InvalidArgumentException('Refund deduction exceeds accounting range.');
        }
        $lines = [['accountCode'=>'guest_deposit_liability','debitMinor'=>$gross,'creditMinor'=>0]];
        if ($feeMinor > 0) $lines[] = ['accountCode'=>'gateway_processing_fee_expense','debitMinor'=>$feeMinor,'creditMinor'=>0];
        $lines[] = ['accountCode'=>'gateway_clearing','debitMinor'=>0,'creditMinor'=>$gross+$feeMinor];
        return ['principalMinor'=>$gross,'feeMinor'=>$feeMinor,'deductionMinor'=>$gross+$feeMinor,
            'allocations'=>$rows,'journalLines'=>$lines,'requiresFinanceReview'=>true];
    }
}
