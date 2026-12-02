<?php

declare(strict_types=1);

use App\Services\Finance\MultiRoomGatewayAccountingPlan as Plan;

function multiRoomPlanFixture(): array
{
    return [
        ['roomTotalMinor'=>280000,'taxMinor'=>30000,'advanceMinor'=>140000,'securityDepositMinor'=>50000],
        ['roomTotalMinor'=>336000,'taxMinor'=>36000,'advanceMinor'=>168000,'securityDepositMinor'=>50000],
    ];
}

it('reconciles one receipt and independent room deposits exactly', function (): void {
    $p = Plan::build(multiRoomPlanFixture(),7700);
    expect($p['advanceMinor'])->toBe(308000)
        ->and($p['netMinor'])->toBe(300300)
        ->and($p['dueAtHotelMinor'])->toBe(408000)
        ->and($p['recovery']['unappliedReceiptMinor'])->toBe(308000);
    expect(array_sum(array_column($p['receiptJournalLines'],'debitMinor')))->toBe(308000)
        ->and(array_sum(array_column($p['receiptJournalLines'],'creditMinor')))->toBe(308000);
    foreach ($p['allocations'] as $room) {
        expect(array_sum(array_column($room['depositJournalLines'],'debitMinor')))->toBe($room['advanceMinor'])
            ->and(array_sum(array_column($room['depositJournalLines'],'creditMinor')))->toBe($room['advanceMinor']);
    }
});

it('rejects gross mismatch, impossible advance and out of range fees', function (): void {
    expect(fn()=>Plan::build(multiRoomPlanFixture(),308001))->toThrow(InvalidArgumentException::class);
    $rooms = multiRoomPlanFixture(); $rooms[0]['advanceMinor'] = 280001;
    expect(fn()=>Plan::build($rooms,0))->toThrow(InvalidArgumentException::class);
    $rooms[0]['advanceMinor']=0; $rooms[1]['advanceMinor']=0;
    expect(fn()=>Plan::build($rooms,0))->toThrow(InvalidArgumentException::class);
});

it('allocates explicit partial and full unapplied deposit refunds without over-refunding', function (): void {
    $p = Plan::build(multiRoomPlanFixture(),7700);
    $r = ['position'=>1,'refundMinor'=>50000,'previousRefundMinor'=>20000,'appliedMinor'=>30000];
    $partial = Plan::refund($p,[$r],200);
    expect($partial['principalMinor'])->toBe(50000)->and($partial['deductionMinor'])->toBe(50200)
        ->and($partial['allocations'][0]['remainingDepositMinor'])->toBe(40000);
    expect(array_sum(array_column($partial['journalLines'],'debitMinor')))->toBe(50200)
        ->and(array_sum(array_column($partial['journalLines'],'creditMinor')))->toBe(50200);
    expect(fn()=>Plan::refund($p,[$r,$r]))->toThrow(InvalidArgumentException::class);
    expect(fn()=>Plan::refund($p,[[...$r,'refundMinor'=>90001]]))->toThrow(InvalidArgumentException::class);
    $full = Plan::refund($p,[['position'=>1,'refundMinor'=>140000,'previousRefundMinor'=>0,'appliedMinor'=>0],
        ['position'=>2,'refundMinor'=>168000,'previousRefundMinor'=>0,'appliedMinor'=>0]]);
    expect($full['principalMinor'])->toBe(308000);
});
