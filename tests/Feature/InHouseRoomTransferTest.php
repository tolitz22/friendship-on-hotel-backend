<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('transfers an in-house booking only to a ready same-category room and preserves history and turnover', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-10T09:00:00+08:00'));
    $hotel = Hotel::create(['name' => 'Transfer hotel', 'timezone' => 'Asia/Manila','currency' => 'PHP']);
    $type = RoomType::create(['hotel_id' => $hotel->id,'name' => 'Standard','max_occupancy' => 2]);
    $a = Room::create(['hotel_id' => $hotel->id,'room_type_id' => $type->id,'number' => '101']);
    $b = Room::create(['hotel_id' => $hotel->id,'room_type_id' => $type->id,'number' => '102']);
    $guest = $hotel->guests()->create(['first_name' => 'Room','last_name' => 'Transfer']);
    $admin = User::create(['name' => 'Transfer admin','email' => uniqid().'@example.test','password' => 'Password123456!']);
    HotelMembership::create(['hotel_id' => $hotel->id,'user_id' => $admin->id,'role' => 'admin','is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read','hotel:write']);
    $base = '/api/v1/hotels/'.$hotel->id;
    $booking = $this->postJson($base.'/bookings', ['idempotencyKey' => 'transfer-'.uniqid(),'guestId' => $guest->id,
        'roomTypeId' => $type->id,'checkIn' => '2026-12-10','checkOut' => '2026-12-13'])->assertCreated()->json('data.id');
    $path = $base.'/bookings/'.$booking;
    $this->patchJson($path.'/assign-room',['roomId' => $a->id])->assertOk();
    $payload = ['fromRoomId' => $a->id,'roomId' => $b->id,'reason' => 'Guest reported an air conditioning issue','guestMoved' => true];
    $this->postJson($path.'/transfer-room',$payload)->assertStatus(409);
    $this->postJson($path.'/check-in')->assertOk();
    $this->travelTo(new DateTimeImmutable('2026-12-11T09:00:00+08:00'));
    $this->postJson($path.'/transfer-room',$payload)->assertStatus(409);
    app(\App\Domain\Reservations\RoomReadinessService::class)->inspect($hotel, (int) $b->id, (int) $admin->id,
        ['cleaningVerified' => true,'safetyVerified' => true,'amenitiesVerified' => true,'note' => 'Ready for room transfer']);
    $this->postJson($path.'/transfer-room', array_replace($payload, ['guestMoved' => false]))->assertUnprocessable();
    $before = DB::table('reservation_folios')->where('hotel_id',$hotel->id)->get()->all();
    $task = $this->postJson($path.'/transfer-room',$payload)->assertOk()
        ->assertJsonPath('data.roomId',(string) $b->id)->json('data.housekeepingTaskId');
    $this->postJson($path.'/transfer-room',$payload)->assertStatus(409);
    $this->assertDatabaseHas('reservation_records',['id' => $booking,'assigned_room_id' => $b->id,'lifecycle_state' => 'checked_in']);
    $this->assertDatabaseHas('housekeeping_tasks',['id' => $task,'room_id' => $a->id,'status' => 'todo','type' => 'checkout_clean']);
    $this->assertDatabaseCount('reservation_room_transfers',1);
    expect(DB::table('reservation_folios')->where('hotel_id',$hotel->id)->get()->all())->toEqual($before);
    $calendar = $this->getJson($base.'/room-calendar?start=2026-12-10&end=2026-12-14')->assertOk()->json('data.bookings');
    expect(collect($calendar)->firstWhere('roomId',(string) $a->id)['checkOut'])->toBe('2026-12-11');
    expect(collect($calendar)->firstWhere('roomId',(string) $b->id)['checkIn'])->toBe('2026-12-11');
    $this->travelTo(new DateTimeImmutable('2026-12-13T09:00:00+08:00'));
    $this->postJson($path.'/check-out')->assertOk();
    $this->getJson($path.'/turnover')->assertOk()->assertJsonPath('data.task.roomId',(string) $b->id);
});
