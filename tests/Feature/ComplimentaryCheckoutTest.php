<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('allows empty complimentary checkout but blocks unresolved charges and deposits', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Manila'));
    config(['booking.complimentary_enabled' => true, 'booking.tax_charge_writes_enabled' => false,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.simplified_cashier_mode' => true]);
    $hotel = Hotel::create(['name' => 'Complimentary checkout QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $staff = function () use ($hotel): User {
        $user = User::create(['name' => 'QA Admin', 'email' => uniqid('comp-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
        return $user;
    };
    $admin = $staff();
    $reviewer = $staff();
    $abilities = ['hotel:read', 'hotel:write', 'booking:write'];
    Sanctum::actingAs($admin, $abilities);
    $base = '/api/v1/hotels/'.$hotel->id;
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $paths = [];
    foreach (['101', '102', '103'] as $number) {
        $room = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => $number]);
        $id = $this->postJson($base.'/bookings', [
            'idempotencyKey' => 'comp-checkout-'.$number, 'guestId' => $guest, 'roomTypeId' => $type->id,
            'ratePlanId' => $rate, 'checkIn' => '2026-12-02', 'checkOut' => '2026-12-03',
            'assignedRoomId' => $room->id, 'complimentary' => ['reason' => 'Owner guest'],
        ])->assertCreated()->json('data.id');
        $paths[] = [$base.'/bookings/'.$id, $id, $room];
        $this->postJson($base.'/bookings/'.$id.'/check-in')->assertOk();
    }
    [[$empty, $emptyId, $emptyRoom], [$incidental, $incidentalId], [$deposit, $depositId]] = $paths;
    $this->postJson($incidental.'/folio-adjustments', ['requestKey' => 'comp-incidental-charge',
        'kind' => 'debit', 'amountMinor' => 30000, 'reason' => 'Synthetic extra charge'])->assertCreated();
    $payment = $this->postJson($deposit.'/payment-records', ['requestKey' => 'comp-bank-deposit',
        'method' => 'bank_transfer', 'reference' => 'COMP-DEPOSIT-QA', 'amountMinor' => 100000])->assertCreated()->json('data.id');
    Sanctum::actingAs($reviewer, $abilities);
    $this->postJson($deposit.'/payment-records/'.$payment.'/review', ['decision' => 'confirm',
        'note' => 'Synthetic deposit reviewed'])->assertOk();
    Sanctum::actingAs($admin, $abilities);
    $verification = $this->postJson($deposit.'/payment-records/'.$payment.'/verification', [
        'evidenceKind' => 'bank_statement', 'evidenceReference' => 'COMP-QA-STMT'])->assertCreated()->json('data.id');
    Sanctum::actingAs($reviewer, $abilities);
    $this->postJson($deposit.'/settlement-verifications/'.$verification.'/review', [
        'decision' => 'verify', 'note' => 'Synthetic statement independently verified'])->assertOk();
    Sanctum::actingAs($admin, $abilities);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 11:00:00', 'Asia/Manila'));
    $this->postJson($empty.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
    $this->assertDatabaseHas('simplified_cash_checkout_audits', ['reservation_record_id' => $emptyId,
        'recorded_charges_minor' => 0, 'net_cash_minor' => 0, 'receipt_count' => 0]);
    $this->getJson($empty.'/turnover')->assertOk()->assertJsonPath('data.task.roomId', (string) $emptyRoom->id);
    $this->assertDatabaseCount('cashier_shifts', 0);
    $this->postJson($incidental.'/check-out')->assertConflict();
    $this->getJson($deposit.'/settlement-statement')->assertOk()->assertJsonPath('data.unallocatedVerifiedDepositsMinor', 100000);
    $this->postJson($deposit.'/check-out')->assertConflict();
    $refund = ['requestKey' => 'comp-refund-request', 'paymentRecordId' => $payment,
        'amountMinor' => 100000, 'reason' => 'Return synthetic security deposit'];
    $this->postJson($deposit.'/refund-requests', array_replace($refund, ['amountMinor' => 100001]))->assertConflict();
    $refundId = $this->postJson($deposit.'/refund-requests', $refund)->assertCreated()->json('data.id');
    $this->postJson($deposit.'/refund-requests', array_replace($refund, ['requestKey' => 'comp-excess-refund', 'amountMinor' => 1]))->assertConflict();
    Sanctum::actingAs($reviewer, $abilities);
    $this->postJson($deposit.'/refund-requests/'.$refundId.'/review', ['decision' => 'approve',
        'note' => 'Synthetic refund approval only'])->assertOk();
    $this->postJson($deposit.'/check-out')->assertConflict();
    foreach ([$incidentalId, $depositId] as $blocked) {
        $this->assertDatabaseHas('reservation_records', ['id' => $blocked, 'lifecycle_state' => 'checked_in']);
        $this->assertDatabaseMissing('simplified_cash_checkout_audits', ['reservation_record_id' => $blocked]);
        $this->assertDatabaseMissing('reservation_turnover_links', ['reservation_record_id' => $blocked]);
    }
});
