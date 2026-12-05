<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function calendarMoveActor(Hotel $hotel, string $role, array $abilities, bool $owner = false): User
{
    $user = User::create(['name' => 'Calendar test actor', 'email' => uniqid('calendar-').'@example.test',
        'password' => 'synthetic-password', 'is_active' => true]);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id,
        'role' => $role, 'is_owner' => $owner, 'is_active' => true]);
    Sanctum::actingAs($user, $abilities);

    return $user;
}

function calendarMoveFixture(): array
{
    $hotel = Hotel::create(['name' => 'Calendar regression', 'timezone' => 'Asia/Manila']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $room = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $other = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '102']);
    $guest = $hotel->guests()->create(['first_name' => 'Calendar', 'last_name' => 'Guest']);
    $base = '/api/v1/hotels/'.$hotel->id;

    return [$hotel, $type, $room, $other, $guest, $base];
}

it('rejects past calendar moves by reception even with booking write authority', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    calendarMoveActor($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    $id = $this->postJson($base.'/bookings', [
        'idempotencyKey' => 'calendar-past-regression-01', 'guestId' => $guest->id,
        'roomTypeId' => $type->id, 'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
    ])->assertCreated()->json('data.id');
    $payload = ['checkIn' => '2026-12-04', 'checkOut' => '2026-12-06', 'roomId' => $room->id];
    $this->postJson($base.'/bookings/'.$id.'/calendar-move/preview', $payload)->assertForbidden();
    $this->patchJson($base.'/bookings/'.$id.'/calendar-move', $payload)->assertForbidden();
    expect(DB::table('reservation_records')->where('id', $id)->value('check_in'))->toBe('2026-12-10');
    expect(DB::table('reservation_date_amendments')->where('reservation_record_id', $id)->count())->toBe(0);
});

it('rejects calendar moves without booking write token or required delegated grants', function (): void {
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    $payload = ['checkIn' => '2026-12-10', 'checkOut' => '2026-12-12'];
    calendarMoveActor($hotel, 'front_desk', ['hotel:read']);
    $this->postJson($base.'/bookings/1/calendar-move/preview', $payload)->assertForbidden();
    $this->patchJson($base.'/bookings/1/calendar-move', $payload)->assertForbidden();
    $worker = calendarMoveActor($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    HotelMembership::where('hotel_id', $hotel->id)->where('user_id', $worker->id)
        ->update(['permission_overrides' => json_encode(['reservation.read', 'calendar.read', 'booking.assign_room'])]);
    $this->postJson($base.'/bookings/1/calendar-group-move/preview', $payload)->assertForbidden();
    $this->patchJson($base.'/bookings/1/calendar-group-move', [...$payload, 'reviewFingerprint' => str_repeat('a', 64)])->assertForbidden();
});

it('rejects a linked move with insufficient combined inventory without changing any room', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    calendarMoveActor($hotel, 'admin', ['hotel:read', 'hotel:write']);
    $second = $hotel->guests()->create(['first_name' => 'Second', 'last_name' => 'Guest']);
    $group = $this->postJson($base.'/group-reservations', [
        'idempotencyKey' => 'calendar-group-regression-01', 'name' => 'Linked test', 'contactName' => 'Test contact',
        'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
        'rooms' => [['guestId' => $guest->id, 'roomTypeId' => $type->id],
            ['guestId' => $second->id, 'roomTypeId' => $type->id]],
    ])->assertCreated()->json('data.id');
    $ids = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
        ->where('group_reservation_id', $group)->orderBy('position')->pluck('reservation_record_id');
    $this->postJson($base.'/inventory-blocks', ['roomId' => $other->id,
        'checkIn' => '2026-12-15', 'checkOut' => '2026-12-17', 'reason' => 'Regression maintenance'])->assertCreated();
    $payload = ['checkIn' => '2026-12-15', 'checkOut' => '2026-12-17'];
    $url = $base.'/bookings/'.$ids->first().'/calendar-group-move';
    $this->postJson($url.'/preview', $payload)->assertStatus(409);
    $this->patchJson($url, [...$payload, 'reviewFingerprint' => str_repeat('a', 64)])->assertStatus(409);
    expect(DB::table('reservation_records')->whereIn('id', $ids)->where('check_in', '2026-12-10')
        ->where('check_out', '2026-12-12')->count())->toBe(2);
    expect(DB::table('reservation_date_amendments')->whereIn('reservation_record_id', $ids)->count())->toBe(0);
    expect(DB::table('reservation_pricing_revisions')->whereIn('reservation_record_id', $ids)->count())->toBe(0);
});

it('allows an authorized administrator or owner to move an unpriced booking to a past date', function (bool $owner): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    $actor = calendarMoveActor($hotel, 'admin', ['hotel:read', 'hotel:write'], $owner);
    $id = $this->postJson($base.'/bookings', [
        'idempotencyKey' => 'calendar-admin-past-01', 'guestId' => $guest->id,
        'roomTypeId' => $type->id, 'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
    ])->assertCreated()->json('data.id');
    expect(DB::table('reservation_folios')->where('reservation_record_id', $id)->exists())->toBeFalse();
    $this->patchJson($base.'/bookings/'.$id.'/calendar-move', [
        'checkIn' => '2026-12-03', 'checkOut' => '2026-12-05', 'roomId' => $other->id,
    ])->assertOk()->assertJsonPath('data.checkIn', '2026-12-03');
    $record = DB::table('reservation_records')->where('id', $id)->first();
    expect($record->check_out)->toBe('2026-12-05')
        ->and((int) $record->assigned_room_id)->toBe((int) $other->id)
        ->and($record->lifecycle_state)->toBe('confirmed');
    $this->assertDatabaseHas('reservation_date_amendments', [
        'reservation_record_id' => $id, 'actor_id' => $actor->id,
        'old_check_in' => '2026-12-10', 'new_check_in' => '2026-12-03',
    ]);
})->with([false, true]);

it('allows a receptionist with booking write authority to move an unpriced future booking', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    calendarMoveActor($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    $id = $this->postJson($base.'/bookings', [
        'idempotencyKey' => 'calendar-reception-future-01', 'guestId' => $guest->id,
        'roomTypeId' => $type->id, 'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
    ])->assertCreated()->json('data.id');
    $this->patchJson($base.'/bookings/'.$id.'/calendar-move', [
        'checkIn' => '2026-12-15', 'checkOut' => '2026-12-17', 'roomId' => $room->id,
    ])->assertOk()->assertJsonPath('data.checkOut', '2026-12-17');
    $this->assertDatabaseHas('reservation_records', [
        'id' => $id, 'check_in' => '2026-12-15', 'check_out' => '2026-12-17',
        'assigned_room_id' => $room->id, 'lifecycle_state' => 'confirmed',
    ]);
});

function calendarMoveRate(Hotel $hotel, RoomType $type, User $actor): int
{
    return DB::table('room_rate_plans')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'name' => 'Calendar BAR',
        'nightly_minor' => 250000, 'currency' => 'PHP', 'is_active' => true,
        'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('preserves original priced charges when an owner or admin moves a stay into an open historical period', function (bool $owner): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    config(['booking.priced_amendments_enabled' => true]);
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    $actor = calendarMoveActor($hotel, 'admin', ['hotel:read', 'hotel:write'], $owner);
    $rate = calendarMoveRate($hotel, $type, $actor);
    $id = $this->postJson($base.'/bookings', [
        'idempotencyKey' => 'calendar-priced-past-01', 'guestId' => $guest->id,
        'roomTypeId' => $type->id, 'ratePlanId' => $rate,
        'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
    ])->assertCreated()->json('data.id');
    $url = $base.'/bookings/'.$id.'/calendar-move';
    $payload = ['checkIn' => '2026-12-03', 'checkOut' => '2026-12-05',
        'roomId' => $other->id, 'pricingMode' => 'keep_original'];
    $review = $this->postJson($url.'/preview', $payload)->assertOk()
        ->assertJsonPath('data.pricedSaveAvailable', true)
        ->assertJsonPath('data.originalRoomSubtotalMinor', 500000)
        ->assertJsonPath('data.proposedRoomSubtotalMinor', 500000)
        ->assertJsonPath('data.differenceMinor', 0)->json('data');
    $this->patchJson($url, [...$payload, 'reviewFingerprint' => $review['reviewFingerprint']])
        ->assertOk()->assertJsonPath('data.saved', true);
    $this->assertDatabaseHas('reservation_records', ['id' => $id, 'check_in' => '2026-12-03',
        'check_out' => '2026-12-05', 'assigned_room_id' => $other->id]);
    $this->assertDatabaseHas('reservation_pricing_revisions', ['reservation_record_id' => $id,
        'original_subtotal_minor' => 500000, 'replacement_subtotal_minor' => 500000]);
    $this->getJson($base.'/bookings/'.$id.'/folio-ledger')->assertOk()
        ->assertJsonPath('data.summary.roomSubtotalMinor', 500000);
})->with([false, true]);

it('rolls back the first linked room and its financial writes when the second save fails', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-05 12:00:00 Asia/Manila'));
    config(['booking.priced_amendments_enabled' => true]);
    [$hotel, $type, $room, $other, $guest, $base] = calendarMoveFixture();
    $actor = calendarMoveActor($hotel, 'admin', ['hotel:read', 'hotel:write']);
    $rate = calendarMoveRate($hotel, $type, $actor);
    $second = $hotel->guests()->create(['first_name' => 'Second', 'last_name' => 'Guest']);
    $group = $this->postJson($base.'/group-reservations', [
        'idempotencyKey' => 'calendar-rollback-priced-01', 'name' => 'Rollback group',
        'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
        'rooms' => array_map(fn ($g) => ['guestId' => $g->id, 'roomTypeId' => $type->id, 'ratePlanId' => $rate], [$guest, $second]),
    ])->assertCreated()->json('data.id');
    $ids = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
        ->where('group_reservation_id', $group)->orderBy('reservation_record_id')->pluck('reservation_record_id');
    $url = $base.'/bookings/'.$ids->first().'/calendar-group-move';
    $payload = ['checkIn' => '2026-12-15', 'checkOut' => '2026-12-17', 'pricingMode' => 'keep_original'];
    $review = $this->postJson($url.'/preview', $payload)->assertOk()->assertJsonCount(2, 'data.rooms')->json('data');
    $folioIds = DB::table('reservation_folios')->whereIn('reservation_record_id', $ids)->pluck('id');
    $entryCount = DB::table('folio_entries')->whereIn('folio_id', $folioIds)->count();
    $eventCount = DB::table('reservation_booking_events')->whereIn('reservation_record_id', $ids)->count();
    $updates = 0;
    $armed = true;
    DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$updates, &$armed): void {
        if ($armed && preg_match('/^update\s+["`]?reservation_records["`]?\s/i', $query->sql) && ++$updates === 2) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'Injected second room failure');
        }
    });
    try {
        $this->patchJson($url, [...$payload, 'reviewFingerprint' => $review['reviewFingerprint']])
            ->assertStatus(409)->assertJsonPath('message', 'Injected second room failure');
    } finally {
        $armed = false;
    }
    expect($updates)->toBe(2);
    expect(DB::table('reservation_records')->whereIn('id', $ids)->where('check_in', '2026-12-10')
        ->where('check_out', '2026-12-12')->count())->toBe(2);
    expect(DB::table('reservation_pricing_revisions')->whereIn('reservation_record_id', $ids)->count())->toBe(0);
    expect(DB::table('reservation_date_amendments')->whereIn('reservation_record_id', $ids)->count())->toBe(0);
    expect(DB::table('folio_entries')->whereIn('folio_id', $folioIds)->count())->toBe($entryCount);
    expect(DB::table('reservation_booking_events')->whereIn('reservation_record_id', $ids)->count())->toBe($eventCount);
    // A retry of the same valid review succeeds once the injected failure is removed.
    $this->patchJson($url, [...$payload, 'reviewFingerprint' => $review['reviewFingerprint']])
        ->assertOk()->assertJsonPath('data.saved', true);
    expect(DB::table('reservation_records')->whereIn('id', $ids)->where('check_in', '2026-12-15')->count())->toBe(2);
    expect(DB::table('reservation_pricing_revisions')->whereIn('reservation_record_id', $ids)->count())->toBe(2);
});
