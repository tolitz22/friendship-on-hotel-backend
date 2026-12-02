<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns only selected hotel room bookings and blocks for a week', function (): void {
    $hotel = Hotel::create(['name' => 'Calendar Test', 'timezone' => 'Asia/Manila']);
    $other = Hotel::create(['name' => 'Other Hotel']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $otherType = RoomType::create(['hotel_id' => $other->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $room = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $guest = $hotel->guests()->create(['first_name' => 'Synthetic', 'last_name' => 'Calendar']);
    $otherRoom = Room::create(['hotel_id' => $other->id, 'room_type_id' => $otherType->id, 'number' => '900']);
    $otherGuest = $other->guests()->create(['first_name' => 'Other', 'last_name' => 'Hotel']);
    DB::table('reservation_records')->insert([
        ['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
            'guest_id' => $guest->id,
            'assigned_room_id' => $room->id, 'reference' => 'CAL-1',
            'check_in' => '2026-11-18', 'check_out' => '2026-11-20',
            'lifecycle_state' => 'confirmed'],
        ['hotel_id' => $other->id, 'room_type_id' => $otherType->id,
            'guest_id' => $otherGuest->id,
            'assigned_room_id' => $otherRoom->id, 'reference' => 'SECRET',
            'check_in' => '2026-11-18', 'check_out' => '2026-11-20',
            'lifecycle_state' => 'confirmed'],
        ['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
            'guest_id' => $guest->id,
            'assigned_room_id' => null, 'reference' => 'UNASSIGNED',
            'check_in' => '2026-11-18', 'check_out' => '2026-11-20',
            'lifecycle_state' => 'confirmed'],
    ]);
    $staff = User::create(['name' => 'Calendar Admin', 'email' => 'calendar@example.test',
        'password' => 'fake-long-testing-password', 'is_active' => true]);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $staff->id,
        'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($staff, ['hotel:read', 'hotel:write']);

    $response = $this->getJson('/api/v1/hotels/'.$hotel->id.'/room-calendar?start=2026-11-17&end=2026-11-24');
    $response->assertOk()->assertJsonCount(1, 'data.rooms')
        ->assertJsonCount(1, 'data.bookings')
        ->assertJsonPath('data.bookings.0.reference', 'CAL-1')
        ->assertJsonPath('data.bookings.0.guestName', 'Synthetic Calendar')
        ->assertJsonPath('data.unassignedBookings', 1)
        ->assertJsonPath('meta.checkoutDateExclusive', true);
    expect($response->getContent())->not->toContain('SECRET');
    $this->getJson('/api/v1/hotels/'.$other->id.'/room-calendar?start=2026-11-17&end=2026-11-24')
        ->assertNotFound();
});

it('rejects more than a month and unauthenticated calendar requests', function (): void {
    $hotel = Hotel::create(['name' => 'Calendar Test']);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/room-calendar?start=2026-11-17&end=2026-11-24')
        ->assertUnauthorized();
    $staff = User::create(['name'=>'Test', 'email'=>'calendar-limits@example.test', 'password'=>'fake-testing-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id, 'user_id'=>$staff->id, 'role'=>'admin']);
    Sanctum::actingAs($staff, ['hotel:read']);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/room-calendar?start=2026-11-17&end=2027-02-01')
        ->assertStatus(422);
});

it('filters matching room rows before pagination without discarding their other booking records', function (): void {
    $hotel = Hotel::create(['name' => 'Status Calendar']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $empty = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $room = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '201']);
    $guest = $hotel->guests()->create(['first_name' => 'Calendar', 'last_name' => 'Guest']);
    foreach ([
        ['reference' => 'HISTORY', 'check_in' => '2026-11-18', 'check_out' => '2026-11-19', 'lifecycle_state' => 'checked_out'],
        ['reference' => 'MATCH', 'check_in' => '2026-11-19', 'check_out' => '2026-11-21', 'lifecycle_state' => 'confirmed'],
    ] as $stay) {
        DB::table('reservation_records')->insert($stay + [
            'hotel_id' => $hotel->id, 'room_type_id' => $type->id,
            'guest_id' => $guest->id, 'assigned_room_id' => $room->id,
        ]);
    }
    $staff = User::create(['name' => 'Status Admin', 'email' => 'status-calendar@example.test',
        'password' => 'fake-long-testing-password', 'is_active' => true]);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $staff->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($staff, ['hotel:read', 'hotel:write']);

    $url = '/api/v1/hotels/'.$hotel->id.'/room-calendar?start=2026-11-17&end=2026-11-24&per_page=1';
    $this->getJson($url)->assertOk()->assertJsonPath('data.rooms.0.id', (string) $empty->id)
        ->assertJsonPath('meta.total', 2);
    $this->getJson($url.'&booking_status=confirmed')->assertOk()
        ->assertJsonCount(1, 'data.rooms')->assertJsonPath('data.rooms.0.id', (string) $room->id)
        ->assertJsonPath('meta.total', 1)->assertJsonCount(2, 'data.bookings')
        ->assertJsonPath('data.bookings.0.reference', 'HISTORY')
        ->assertJsonPath('data.bookings.1.reference', 'MATCH');
    $this->getJson($url.'&booking_status=checked_in')->assertOk()
        ->assertJsonCount(0, 'data.rooms')->assertJsonPath('meta.total', 0);
});
