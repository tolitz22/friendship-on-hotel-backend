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

it('protects complimentary additional rooms and extensions with authorization and reviewed pricing', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Manila'));
    config(['booking.complimentary_enabled' => true, 'booking.tax_charge_writes_enabled' => false,
        'booking.dynamic_pricing_enabled' => false]);
    $hotel = Hotel::create(['name' => 'Complimentary extension QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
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
    $rooms = [];
    foreach (['101', '102'] as $number) {
        $rooms[] = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => $number]);
    }
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Guest'])->assertCreated()->json('data.id');
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'QA', 'nightlyMinor' => 250000])->assertCreated()->json('data.id');
    $payload = ['idempotencyKey' => 'comp-extension-parent', 'guestId' => $guest, 'roomTypeId' => $type->id,
        'ratePlanId' => $rate, 'checkIn' => '2026-12-02', 'checkOut' => '2026-12-04',
        'assignedRoomId' => $rooms[0]->id, 'complimentary' => ['reason' => 'Owner guest']];
    $id = $this->postJson($base.'/bookings', $payload)->assertCreated()->json('data.id');
    $path = $base.'/bookings/'.$id;
    $add = ['idempotencyKey' => 'comp-extension-child', 'roomTypeId' => $type->id, 'ratePlanId' => $rate,
        'assignedRoomId' => $rooms[1]->id, 'checkIn' => '2026-12-02', 'checkOut' => '2026-12-04',
        'expectedMinor' => 0, 'currency' => 'PHP'];
    Sanctum::actingAs($desk, $abilities);
    $this->postJson($path.'/additional-rooms', $add)->assertForbidden();
    Sanctum::actingAs($admin, $abilities);
    $this->postJson($path.'/additional-rooms', array_replace($add, ['expectedMinor' => 500000]))->assertUnprocessable();
    $this->postJson($path.'/additional-rooms', array_replace($add, ['assignedRoomId' => $rooms[0]->id]))->assertUnprocessable();
    $this->assertDatabaseCount('reservation_records', 1);
    $this->assertDatabaseCount('group_reservation_members', 0);
    $this->postJson($path.'/additional-rooms', $add)->assertCreated();
    $this->postJson($path.'/additional-rooms', $add)->assertOk()->assertJsonPath('data.idempotentReplay', true);
    $this->assertDatabaseCount('reservation_records', 2);
    $this->assertDatabaseCount('group_reservation_members', 2);
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('is_complimentary', true)->count())->toBe(2);
    $this->assertDatabaseCount('folio_entries', 0);
    $this->postJson($path.'/check-in')->assertOk();
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('lifecycle_state', 'checked_in')->count())->toBe(2);
    $extension = ['expectedCheckOut' => '2026-12-04', 'checkOut' => '2026-12-05'];
    Sanctum::actingAs($desk, $abilities);
    $this->postJson($path.'/extend-stay', $extension)->assertForbidden();
    Sanctum::actingAs($admin, $abilities);
    $quote = $this->postJson($path.'/extend-stay', $extension)->assertOk()
        ->assertJsonPath('data.saved', false)->assertJsonPath('data.isComplimentary', true)
        ->assertJsonPath('data.subtotalMinor', 0)->assertJsonPath('data.waivedRoomValueMinor', 250000)->json('data.quoteToken');
    $this->postJson($path.'/extend-stay', $extension + ['expectedQuoteToken' => str_repeat('0', 64)])->assertConflict();
    $this->assertDatabaseHas('reservation_records', ['id' => $id, 'check_out' => '2026-12-04', 'complimentary_room_value_minor' => 500000]);
    $this->postJson($path.'/extend-stay', $extension + ['expectedQuoteToken' => $quote])->assertOk()->assertJsonPath('data.saved', true);
    $this->assertDatabaseHas('reservation_records', ['id' => $id, 'check_out' => '2026-12-05', 'complimentary_room_value_minor' => 750000]);
    $this->postJson($path.'/extend-stay', $extension + ['expectedQuoteToken' => $quote])->assertConflict();
    $this->assertDatabaseCount('folio_entries', 0);
    $this->assertDatabaseHas('reservation_booking_events', ['reservation_record_id' => $id, 'event_type' => 'stay_extended', 'actor_id' => $admin->id]);
});
