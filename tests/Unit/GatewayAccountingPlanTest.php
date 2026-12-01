<?php

declare(strict_types=1);

use App\Services\Finance\GatewayAccountingPlan;

it('balances a sandbox gateway receipt, deposit reclassification and payout without cash', function (): void {
    $receipt = GatewayAccountingPlan::receipt(140000, 3500, 136500);
    $allocation = GatewayAccountingPlan::allocate(140000, 280000);
    $payout = GatewayAccountingPlan::payout(136500);
    foreach ([$receipt, $allocation['lines'], $payout] as $lines) {
        expect(array_sum(array_column($lines, 'debitMinor')))->toBe(array_sum(array_column($lines, 'creditMinor')));
        expect(array_column($lines, 'accountCode'))->not->toContain('cashier_cash');
    }
    expect($allocation['remainingRoomMinor'])->toBe(140000);
    expect($receipt[2]['accountCode'])->toBe('unapplied_gateway_receipts');
});

it('rejects inconsistent provider amounts and over-allocation', function (): void {
    expect(fn () => GatewayAccountingPlan::receipt(140000, 3500, 136499))->toThrow(InvalidArgumentException::class);
    expect(fn () => GatewayAccountingPlan::allocate(140000, 139999))->toThrow(InvalidArgumentException::class);
    expect(fn () => GatewayAccountingPlan::payout(0))->toThrow(InvalidArgumentException::class);
    expect(GatewayAccountingPlan::receipt(100, 0, 100))->toHaveCount(2);
});
