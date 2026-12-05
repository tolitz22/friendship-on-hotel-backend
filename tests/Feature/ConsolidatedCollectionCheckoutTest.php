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

it('collects one shiftless cash receipt for multiple rooms and checks out atomically only when covered', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Manila'));
    config(['booking.tax_charge_writes_enabled' => false, 'booking.dynamic_pricing_enabled' => false,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.cashier_shifts_enabled' => false,
        'financial_accounting.simplified_cashier_mode' => false]);
    $hotel = Hotel::create(['name' => 'Consolidated QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => false]);
    $user = User::create(['name' => 'QA Admin', 'email' => uniqid('cb-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write', 'booking:write']);
    $base = '/api/v1/hotels/'.$hotel->id;
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $first = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $second = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '102']);
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $dates = ['checkIn' => '2026-12-02', 'checkOut' => '2026-12-03'];
    $id = $this->postJson($base.'/bookings', $dates + [
        'idempotencyKey' => 'cb-test-parent', 'guestId' => $guest, 'roomTypeId' => $type->id,
        'ratePlanId' => $rate, 'assignedRoomId' => $first->id,
    ])->assertCreated()->json('data.id');
    $path = $base.'/bookings/'.$id;
    $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 0])->assertConflict();
    $this->postJson($path.'/additional-rooms', $dates + [
        'idempotencyKey' => 'cb-test-child', 'roomTypeId' => $type->id, 'ratePlanId' => $rate,
        'assignedRoomId' => $second->id, 'expectedMinor' => 250000, 'currency' => 'PHP',
    ])->assertCreated();
    $child = (string) DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', '!=', $id)->value('id');
    $this->getJson($base.'/finance/folios?grouped=1&per_page=1')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.roomCount', 2);
    $this->postJson($path.'/check-in')->assertOk();
    $this->postJson($path.'/consolidated-payment-preview', ['amountMinor' => 500001, 'currency' => 'PHP'])
        ->assertOk()->assertJsonPath('data.canCollect', false);
    $preview = $this->postJson($path.'/consolidated-payment-preview', ['amountMinor' => 300000, 'currency' => 'PHP'])
        ->assertOk()->assertJsonPath('data.canCollect', true)->json('data.previewFingerprint');
    $payment = ['requestKey' => 'cb-test-collection-one', 'method' => 'cash', 'reference' => 'CB-QA-ONE',
        'currency' => 'PHP', 'amountMinor' => 300000, 'previewFingerprint' => $preview];
    $this->postJson($path.'/consolidated-payments', $payment)->assertCreated()
        ->assertJsonPath('data.amountMinor', 300000)->assertJsonCount(2, 'data.roomPayments');
    $this->postJson($path.'/consolidated-payments', $payment)->assertOk()->assertJsonPath('data.replayed', true);
    // The service boundary must preserve the response contract and reject
    // conflicting retries before attempting another allocation.
    $this->postJson($path.'/consolidated-payments', array_replace($payment, ['amountMinor' => 299999]))
        ->assertConflict();
    $this->assertDatabaseCount('folio_payment_records', 2);
    $this->assertDatabaseCount('consolidated_payment_receipts', 1);
    expect(DB::table('reservation_booking_events')->where('hotel_id', $hotel->id)
        ->where('event_type', 'consolidated_payment_recorded')->count())->toBe(1);

    $this->postJson($path.'/consolidated-payments', array_replace($payment, ['requestKey' => 'cb-test-stale-two', 'reference' => 'CB-QA-STALE']))->assertConflict();
    $this->postJson($path.'/consolidated-payments', array_replace($payment, ['requestKey' => 'cb-test-duplicate']))->assertConflict();
    $this->assertDatabaseCount('cashier_shifts', 0);
    $this->assertDatabaseCount('consolidated_payment_receipts', 1);
    $this->getJson($base.'/bookings/'.$child.'/consolidated-bill')->assertOk()
        ->assertJsonPath('data.bookingId', (string) $id)
        ->assertJsonPath('data.currencies.0.outstandingRecordedChargesMinor', 200000)
        ->assertJsonPath('data.checkout.financiallyEligible', false);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 11:00:00', 'Asia/Manila'));
    $this->postJson($path.'/check-out')->assertConflict();
    $this->assertDatabaseCount('reservation_turnover_links', 0);
    $this->assertDatabaseCount('consolidated_checkout_audits', 0);
    $preview = $this->postJson($path.'/consolidated-payment-preview', ['amountMinor' => 200000, 'currency' => 'PHP'])
        ->assertOk()->assertJsonPath('data.canCollect', true)->json('data.previewFingerprint');
    $this->postJson($path.'/consolidated-payments', ['requestKey' => 'cb-test-collection-two', 'method' => 'cash',
        'reference' => 'CB-QA-TWO', 'currency' => 'PHP', 'amountMinor' => 200000, 'previewFingerprint' => $preview])->assertCreated();
    $this->getJson($path.'/consolidated-bill')->assertOk()
        ->assertJsonPath('data.currencies.0.outstandingRecordedChargesMinor', 0)
        ->assertJsonPath('data.checkout.financiallyEligible', true);
    $this->getJson($path.'/settlement-statement')->assertOk()->assertJsonPath('data.consolidatedOperationalCheckout.eligible', true);
    $this->postJson($path.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out')->assertJsonCount(2, 'data.rooms');
    $this->assertDatabaseCount('reservation_turnover_links', 2);
    $this->assertDatabaseCount('consolidated_checkout_audits', 2);
    $this->assertDatabaseCount('cashier_shifts', 0);
    $this->assertDatabaseHas('reservation_booking_events', ['reservation_record_id' => $id, 'event_type' => 'consolidated_payment_recorded']);
    $this->postJson($path.'/check-out')->assertConflict();
    $this->assertDatabaseCount('reservation_turnover_links', 2);
});

it('records, voids and replaces a single-room shift-free cash receipt before checkout', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Manila'));
    config(['booking.tax_charge_writes_enabled' => false, 'booking.dynamic_pricing_enabled' => false,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.cashier_shifts_enabled' => false,
        'financial_accounting.simplified_cashier_mode' => false]);
    $hotel = Hotel::create(['name' => 'Shift-free single QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => false]);
    $actor = User::create(['name' => 'QA Recorder', 'email' => uniqid('single-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
    $manager = User::create(['name' => 'QA Reviewer', 'email' => uniqid('review-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
    foreach ([$actor, $manager] as $user) {
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    }
    Sanctum::actingAs($actor, ['hotel:read', 'hotel:write', 'booking:write']);
    $base = '/api/v1/hotels/'.$hotel->id;
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $room = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $id = $this->postJson($base.'/bookings', [
        'checkIn' => '2026-12-02', 'checkOut' => '2026-12-03', 'idempotencyKey' => 'single-shiftless-booking',
        'guestId' => $guest, 'roomTypeId' => $type->id, 'ratePlanId' => $rate, 'assignedRoomId' => $room->id,
    ])->assertCreated()->json('data.id');
    $path = $base.'/bookings/'.$id;
    $this->postJson($path.'/check-in')->assertOk();
    $collect = function (string $key, string $ref) use ($path): array {
        $preview = $this->postJson($path.'/consolidated-payment-preview', ['amountMinor' => 250000, 'currency' => 'PHP'])
            ->assertOk()->assertJsonPath('data.canCollect', true)->json('data.previewFingerprint');
        return $this->postJson($path.'/consolidated-payments', [
            'requestKey' => $key, 'method' => 'cash', 'reference' => $ref, 'currency' => 'PHP',
            'amountMinor' => 250000, 'previewFingerprint' => $preview,
        ])->assertCreated()->json('data');
    };
    $first = $collect('single-shiftless-first', 'SINGLE-QA-FIRST');
    $paymentId = $first['roomPayments'][0]['paymentId'];
    $void = ['requestKey' => 'single-void-qa', 'reason' => 'Mistaken entry; cash was not received.'];
    $this->postJson($path.'/payment-records/'.$paymentId.'/void', $void)->assertForbidden();
    Sanctum::actingAs($manager, ['hotel:read', 'hotel:write', 'booking:write']);
    $this->postJson($path.'/payment-records/'.$paymentId.'/void', $void)->assertCreated();
    $this->postJson($path.'/payment-records/'.$paymentId.'/void', $void)->assertOk()->assertJsonPath('data.replayed', true);
    $this->assertDatabaseHas('folio_payment_records', ['id' => $paymentId, 'status' => 'voided']);
    $this->getJson($path.'/settlement-statement')->assertOk()->assertJsonPath('data.consolidatedOperationalCheckout.eligible', false);
    Sanctum::actingAs($actor, ['hotel:read', 'hotel:write', 'booking:write']);
    $collect('single-shiftless-second', 'SINGLE-QA-SECOND');
    $this->getJson($path.'/settlement-statement')->assertOk()->assertJsonPath('data.consolidatedOperationalCheckout.eligible', true);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 11:00:00', 'Asia/Manila'));
    $this->postJson($path.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
    $this->assertDatabaseCount('cashier_shifts', 0);
    $this->assertDatabaseCount('consolidated_payment_receipts', 2);
    $this->assertDatabaseCount('folio_payment_voids', 1);
    $this->assertDatabaseCount('consolidated_checkout_audits', 1);
});

it('allows granted reception to collect a bank transfer without routine manager confirmation and rejects revoked access', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Manila'));
    config(['booking.tax_charge_writes_enabled' => false, 'booking.dynamic_pricing_enabled' => false,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.cashier_shifts_enabled' => false,
        'financial_accounting.simplified_cashier_mode' => false]);
    $hotel = Hotel::create(['name' => 'Consolidated QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => false]);
    $user = User::create(['name' => 'QA Admin', 'email' => uniqid('cb-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write', 'booking:write']);
    $base = '/api/v1/hotels/'.$hotel->id;
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $first = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $second = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '102']);
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $dates = ['checkIn' => '2026-12-02', 'checkOut' => '2026-12-03'];
    $id = $this->postJson($base.'/bookings', $dates + [
        'idempotencyKey' => 'cb-test-parent', 'guestId' => $guest, 'roomTypeId' => $type->id,
        'ratePlanId' => $rate, 'assignedRoomId' => $first->id,
    ])->assertCreated()->json('data.id');
    $path = $base.'/bookings/'.$id;
    $staff = User::create(['name' => 'QA Reception', 'email' => uniqid('cb-desk-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
    $membership = HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $staff->id, 'role' => 'front_desk', 'is_active' => true, 'permission_overrides' => ['finance.read']]);
    Sanctum::actingAs($staff, ['hotel:read', 'booking:write']);
    $quote = ['amountMinor' => 100000, 'currency' => 'PHP'];
    $this->postJson($path.'/consolidated-payment-preview', $quote)->assertForbidden();
    $membership->update(['permission_overrides' => ['finance.read', 'finance.collect']]);
    $preview = $this->postJson($path.'/consolidated-payment-preview', $quote)
        ->assertOk()->assertJsonPath('data.canCollect', true)->json('data.previewFingerprint');
    $input = $quote + ['requestKey' => 'cb-bank-partial-one', 'method' => 'bank_transfer',
        'reference' => 'QA-BANK-PARTIAL', 'previewFingerprint' => $preview];
    $this->postJson($path.'/consolidated-payments', $input)->assertCreated()
        ->assertJsonPath('data.roomPayments.0.status', 'staff_confirmed')
        ->assertJsonPath('data.independentVerificationClaimed', false)
        ->assertJsonPath('data.shiftId', null);
    $this->postJson($path.'/consolidated-payments', $input)->assertOk()->assertJsonPath('data.replayed', true);
    $this->getJson($path.'/consolidated-bill')->assertOk()
        ->assertJsonPath('data.currencies.0.outstandingRecordedChargesMinor', 150000);
    $membership->update(['permission_overrides' => ['finance.read']]);
    $this->postJson($path.'/consolidated-payments', $input)->assertForbidden();
    $this->assertDatabaseCount('consolidated_payment_receipts', 1);
    $this->assertDatabaseCount('cashier_shifts', 0);
    $this->travelBack();
});
