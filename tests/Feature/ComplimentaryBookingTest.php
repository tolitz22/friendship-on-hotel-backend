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

it('requires authorized complimentary creation and preserves ordinary priced bookings', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Manila'));
    config(['booking.complimentary_enabled' => false, 'booking.tax_charge_writes_enabled' => false]);
    $hotel = Hotel::create(['name' => 'Complimentary creation QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $staff = function (string $role) use ($hotel): User {
        $user = User::create(['name' => $role, 'email' => uniqid('comp-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        return $user;
    };
    $admin = $staff('admin');
    $desk = $staff('front_desk');
    $abilities = ['hotel:read', 'hotel:write', 'booking:write'];
    Sanctum::actingAs($admin, $abilities);
    $base = '/api/v1/hotels/'.$hotel->id;
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    foreach (['101', '102'] as $number) {
        Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => $number]);
    }
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'Standard QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $payload = ['idempotencyKey' => 'comp-creation-qa-001', 'guestId' => $guest, 'roomTypeId' => $type->id,
        'ratePlanId' => $rate, 'checkIn' => '2026-12-02', 'checkOut' => '2026-12-04',
        'complimentary' => ['reason' => 'Owner guest'],
        'paymentPlan' => ['advanceMinor' => 0, 'advanceTiming' => 'check_in', 'securityMinor' => 100000]];
    $url = $base.'/bookings';
    $this->postJson($url, $payload)->assertForbidden();
    config(['booking.complimentary_enabled' => true]);
    Sanctum::actingAs($desk, $abilities);
    $this->postJson($url, $payload)->assertForbidden();
    Sanctum::actingAs($admin, $abilities);
    $this->postJson($url, array_replace($payload, ['complimentary' => ['reason' => ' ']]))->assertUnprocessable();
    $this->postJson($url, array_replace($payload, ['paymentPlan' => array_replace($payload['paymentPlan'], ['advanceMinor' => 100])]))->assertUnprocessable();
    config(['booking.tax_charge_writes_enabled' => true, 'booking.tax_charge_hotel_ids' => (string) $hotel->id]);
    $this->postJson($url, $payload)->assertConflict();
    config(['booking.tax_charge_writes_enabled' => false]);
    $this->assertDatabaseCount('reservation_records', 0);
    $id = $this->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.isComplimentary', true)
        ->assertJsonPath('data.complimentaryRoomValueMinor', 500000)
        ->assertJsonPath('data.paymentPlan.securityMinor', 100000)->json('data.id');
    $this->assertDatabaseHas('reservation_records', ['id' => $id, 'complimentary_authorized_by' => $admin->id,
        'complimentary_reason' => 'Owner guest', 'complimentary_rate_plan_id' => $rate, 'lifecycle_state' => 'confirmed']);
    $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)->where('reservation_record_id', $id)->value('id');
    expect($folio)->not->toBeNull();
    $this->assertDatabaseMissing('folio_entries', ['folio_id' => $folio]);
    $this->assertDatabaseMissing('folio_payment_records', ['folio_id' => $folio]);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.idempotentReplay', true);
    $this->postJson($url, array_replace($payload, ['complimentary' => ['reason' => 'Changed reason']]))->assertConflict();
    $paid = array_replace($payload, ['idempotencyKey' => 'comp-creation-qa-paid']);
    unset($paid['complimentary'], $paid['paymentPlan']);
    $paidId = $this->postJson($url, $paid)->assertCreated()->assertJsonPath('data.isComplimentary', false)->json('data.id');
    $paidFolio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)->where('reservation_record_id', $paidId)->value('id');
    expect((int) DB::table('folio_entries')->where('folio_id', $paidFolio)->sum('amount_minor'))->toBe(500000);
    $this->assertDatabaseCount('reservation_records', 2);
});
