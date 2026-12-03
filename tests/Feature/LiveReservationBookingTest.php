<?php

declare(strict_types=1);

use App\Models\Guest;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function bookingTestHotel(int $capacity = 1): array
{
    $hotel = Hotel::create(['name' => 'Booking Test Hotel']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    for ($i = 1; $i <= $capacity; $i++) {
        Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => (string) (100 + $i)]);
    }
    $guest = $hotel->guests()->create(['first_name' => 'Hotel', 'last_name' => 'Guest']);

    return [$hotel, $type, $guest];
}

function bookingAdmin(Hotel $hotel, string $role = 'admin', array $abilities = ['hotel:read', 'hotel:write']): void
{
    $user = User::create([
        'name' => 'Booking Actor',
        'email' => 'booking-'.uniqid().'@example.test',
        'password' => 'TestPassword123!',
    ]);
    HotelMembership::create([
        'hotel_id' => $hotel->id, 'user_id' => $user->id,
        'role' => $role, 'is_active' => true,
    ]);
    Sanctum::actingAs($user, $abilities);
}

function bookingPayload(RoomType $type, Guest $guest, string $key = 'request-0001'): array
{
    return [
        'idempotencyKey' => $key,
        'guestId' => $guest->id,
        'roomTypeId' => $type->id,
        'checkIn' => '2026-12-01',
        'checkOut' => '2026-12-03',
    ];
}

it('creates a confirmed booking and writes an audit event', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);

    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings', bookingPayload($type, $guest))
        ->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.guestId', (string) $guest->id)
        ->assertJsonPath('data.assignedRoomId', null);

    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->count())->toBe(1);
    expect(DB::table('reservation_booking_events')->where('hotel_id', $hotel->id)->count())->toBe(1);
});

it('replays an identical idempotency key and rejects reuse with new data', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $payload = bookingPayload($type, $guest);

    $first = $this->postJson($path, $payload)->assertCreated()->json('data.id');
    $this->postJson($path, $payload)->assertOk()
        ->assertJsonPath('data.id', $first)
        ->assertJsonPath('data.idempotentReplay', true);

    $this->postJson($path, array_replace($payload, ['checkOut' => '2026-12-04']))
        ->assertStatus(409);

    expect(DB::table('reservation_records')->count())->toBe(1);
    expect(DB::table('reservation_booking_events')->count())->toBe(1);
});

it('prevents selling the same room type beyond nightly capacity', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';

    $this->postJson($path, bookingPayload($type, $guest))->assertCreated();
    $this->postJson($path, array_replace(bookingPayload($type, $guest, 'request-0002'), [
        'checkIn' => '2026-12-02', 'checkOut' => '2026-12-04',
    ]))->assertStatus(409);

    $this->postJson($path, array_replace(bookingPayload($type, $guest, 'request-0003'), [
        'checkIn' => '2026-12-03', 'checkOut' => '2026-12-04',
    ]))->assertCreated();
    expect(DB::table('reservation_records')->count())->toBe(2);
});

it('releases room-type capacity after staff cancellation', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $id = $this->postJson($path, bookingPayload($type, $guest))->assertCreated()->json('data.id');

    $this->postJson($path.'/'.$id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson($path, bookingPayload($type, $guest, 'request-0002'))->assertCreated();
    $this->postJson($path.'/'.$id.'/cancel')->assertStatus(409);

    expect(DB::table('reservation_booking_events')->count())->toBe(3);
});

it('blocks unclassified legacy reservations until reconciled', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    DB::table('reservation_records')->insert([
        'hotel_id' => $hotel->id,
        'room_type_id' => $type->id,
        'reference' => 'LEGACY-UNKNOWN',
        'check_in' => '2026-12-01',
        'check_out' => '2026-12-03',
        'lifecycle_state' => null,
    ]);
    bookingAdmin($hotel);
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings', bookingPayload($type, $guest))
        ->assertStatus(409);
});

it('enforces hotel guest and room type isolation', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    [$other, $otherType, $otherGuest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';

    $this->postJson($path, bookingPayload($otherType, $guest))->assertNotFound();
    $this->postJson($path, bookingPayload($type, $otherGuest))->assertNotFound();
    $this->postJson('/api/v1/hotels/'.$other->id.'/bookings', bookingPayload($otherType, $otherGuest))
        ->assertNotFound();
    expect(DB::table('reservation_records')->count())->toBe(0);
});

it('requires admin membership and write permission for booking mutations', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $this->postJson($path, bookingPayload($type, $guest))->assertUnauthorized();

    bookingAdmin($hotel, 'front_desk');
    $this->postJson($path, bookingPayload($type, $guest))->assertForbidden();

    bookingAdmin($hotel, 'admin', ['hotel:read']);
    $this->postJson($path, bookingPayload($type, $guest))->assertForbidden();
});

it('rejects zero-night stays and invalid inputs without inserting reservations', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $this->postJson($path, array_replace(bookingPayload($type, $guest), [
        'checkOut' => '2026-12-01',
    ]))->assertUnprocessable();
    $this->postJson($path, array_replace(bookingPayload($type, $guest), [
        'idempotencyKey' => 'short',
    ]))->assertUnprocessable();
    expect(DB::table('reservation_records')->count())->toBe(0);
});

it('quotes and extends a checked-in stay once and preserves its prior room nights', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel(2);
    bookingAdmin($hotel);
    $actorId = DB::table('hotel_memberships')->where('hotel_id', $hotel->id)->value('user_id');
    $rate = DB::table('room_rate_plans')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'created_by' => $actorId,
        'name' => 'Demo rate', 'nightly_minor' => 250000, 'currency' => 'PHP',
    ]);
    $today = now('Asia/Manila')->toImmutable()->startOfDay();
    $due = $today->addDay()->toDateString();
    $newDeparture = $today->addDays(3)->toDateString();
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $id = $this->postJson($path, array_replace(bookingPayload($type, $guest), [
        'checkIn' => $today->toDateString(), 'checkOut' => $due, 'ratePlanId' => $rate,
    ]))->assertCreated()->json('data.id');
    $room = DB::table('rooms')->where('hotel_id', $hotel->id)->orderBy('id')->value('id');
    DB::table('reservation_records')->where('id', $id)->update([
        'lifecycle_state' => 'checked_in', 'assigned_room_id' => $room,
    ]);
    $url = $path.'/'.$id.'/extend-stay';
    $input = ['expectedCheckOut' => $due, 'checkOut' => $newDeparture];
    $this->postJson($url, $input)->assertOk()->assertJsonPath('data.saved', false)
        ->assertJsonPath('data.subtotalMinor', 500000);
    expect(DB::table('folio_entries')->where('hotel_id', $hotel->id)->count())->toBe(1);

    DB::table('room_inventory_blocks')->insert([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'room_id' => $room,
        'check_in' => $due, 'check_out' => $newDeparture, 'reason' => 'Demo repair',
        'created_by' => $actorId,
    ]);
    $this->postJson($url, $input + ['expectedNightlyMinor' => 250000])->assertStatus(409);
    DB::table('room_inventory_blocks')->where('hotel_id', $hotel->id)->update(['is_active' => false]);

    $this->postJson($url, $input + ['expectedNightlyMinor' => 240000])->assertStatus(409);
    $this->postJson($url, $input + ['expectedNightlyMinor' => 250000])->assertOk()
        ->assertJsonPath('data.saved', true)->assertJsonPath('data.checkOut', $newDeparture);
    $this->postJson($url, $input + ['expectedNightlyMinor' => 250000])->assertStatus(409);
    expect(DB::table('folio_entries')->where('hotel_id', $hotel->id)->count())->toBe(3);
    expect(DB::table('reservation_records')->where('id', $id)->value('lifecycle_state'))->toBe('checked_in');
    expect(DB::table('reservation_records')->where('id', $id)->value('check_out'))->toBe($newDeparture);
});

it('shows actionable hotel notifications and moves due checkouts to overdue at noon', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel(3);
    [$other, $otherType, $otherGuest] = bookingTestHotel();
    bookingAdmin($hotel);
    $this->travelTo(now('Asia/Manila')->setTime(11, 59));
    $today = now('Asia/Manila');
    $ownDeparture = DB::table('reservation_records')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'guest_id' => $guest->id,
        'reference' => 'OWN-DEPARTURE', 'check_in' => $today->copy()->subDay()->toDateString(),
        'check_out' => $today->toDateString(), 'lifecycle_state' => 'checked_in',
        'created_at' => now()->subDays(2),
    ]);
    $arrival = DB::table('reservation_records')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'guest_id' => $guest->id,
        'reference' => 'OWN-ARRIVAL', 'check_in' => $today->toDateString(),
        'check_out' => $today->copy()->addDay()->toDateString(), 'lifecycle_state' => 'confirmed',
        'created_at' => now(),
    ]);
    DB::table('reservation_records')->insert([
        'hotel_id' => $other->id, 'room_type_id' => $otherType->id, 'guest_id' => $otherGuest->id,
        'reference' => 'OTHER-ARRIVAL', 'check_in' => $today->toDateString(),
        'check_out' => $today->copy()->addDay()->toDateString(), 'lifecycle_state' => 'confirmed',
        'created_at' => now(),
    ]);

    $url = '/api/v1/hotels/'.$hotel->id.'/front-desk/notifications';
    $this->getJson($url)->assertOk()->assertJsonCount(3, 'data.notifications')
        ->assertJsonPath('data.notifications.0.kind', 'checkout_due')
        ->assertJsonPath('data.notifications.0.bookingId', (string) $ownDeparture)
        ->assertJsonPath('data.notifications.1.kind', 'room_assignment')
        ->assertJsonPath('data.notifications.1.bookingId', (string) $arrival)
        ->assertJsonPath('data.notifications.2.kind', 'new_booking')
        ->assertJsonMissing(['reference' => 'OTHER-ARRIVAL']);

    $this->travel(1)->minutes();
    $this->getJson($url)->assertOk()->assertJsonCount(3, 'data.notifications')
        ->assertJsonPath('data.notifications.0.kind', 'checkout_overdue')
        ->assertJsonMissing(['kind' => 'checkout_due']);

    DB::table('reservation_records')->where('id', $ownDeparture)->update(['lifecycle_state' => 'checked_out']);
    $this->getJson($url)->assertOk()->assertJsonMissing(['bookingId' => (string) $ownDeparture]);
    $this->travelBack();
});

it('persists an unpaid collection plan without recording money and protects its retry key', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $actorId = DB::table('hotel_memberships')->where('hotel_id', $hotel->id)->value('user_id');
    $rate = DB::table('room_rate_plans')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'created_by' => $actorId,
        'name' => 'Demo rate', 'nightly_minor' => 250000, 'currency' => 'PHP',
    ]);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $plan = ['advanceMinor' => 200000, 'advanceTiming' => 'after_booking', 'securityMinor' => 100000];
    $payload = array_replace(bookingPayload($type, $guest), ['ratePlanId' => $rate, 'paymentPlan' => $plan]);
    $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.paymentPlan', $plan);
    $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.paymentPlan', $plan);
    $this->postJson($path, array_replace($payload, ['paymentPlan' => array_replace($plan, ['securityMinor' => 0])]))->assertConflict();
    expect(DB::table('reservation_records')->count())->toBe(1);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('folio_entries')->where('entry_type', 'room_night')->sum('amount_minor'))->toEqual(500000);
});


it('records staff booking sources and filters only the selected hotel channel', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel(2);
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id;
    $payload = bookingPayload($type, $guest) + ['bookingSource' => 'phone'];
    $id = $this->postJson($path.'/bookings', $payload)->assertCreated()
        ->assertJsonPath('data.bookingSource', 'phone')->json('data.id');
    $this->postJson($path.'/bookings', $payload)->assertOk()
        ->assertJsonPath('data.bookingSource', 'phone');
    $this->postJson($path.'/bookings', array_replace($payload, ['bookingSource' => 'walk_in']))
        ->assertStatus(409);
    $this->postJson($path.'/bookings', bookingPayload($type, $guest, 'request-0002'))
        ->assertCreated()->assertJsonPath('data.bookingSource', 'direct');
    $this->getJson($path.'/reservation-records?booking_source=phone')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    $this->getJson($path.'/reservation-records/'.$id)->assertOk()
        ->assertJsonPath('data.bookingSource', 'phone');
});

it('rejects website and arbitrary sources on the staff booking API', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    foreach (['website', 'unknown', 'invalid', null] as $source) {
        $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings',
            bookingPayload($type, $guest) + ['bookingSource' => $source])
            ->assertUnprocessable()->assertJsonValidationErrors('bookingSource');
    }
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->count())->toBe(0);
});


it('optionally assigns a physical room atomically and rejects overlapping room sales', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel(3);
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id;
    $room = DB::table('rooms')->where('hotel_id', $hotel->id)->orderBy('id')->first();
    $payload = bookingPayload($type, $guest) + ['assignedRoomId' => $room->id];
    $choices = $path.'/booking-room-choices?'.http_build_query([
        'roomTypeId' => $type->id, 'checkIn' => $payload['checkIn'], 'checkOut' => $payload['checkOut'],
    ]);
    $this->getJson($choices)->assertOk()->assertJsonPath('data.0.status', 'available');
    $id = $this->postJson($path.'/bookings', $payload)->assertCreated()
        ->assertJsonPath('data.assignedRoomId', (string) $room->id)->json('data.id');
    $this->postJson($path.'/bookings', $payload)->assertOk()->assertJsonPath('data.id', $id);
    $this->getJson($choices)->assertOk()->assertJsonPath('data.0.status', 'unavailable');
    $this->postJson($path.'/bookings', bookingPayload($type, $guest, 'request-0002') + ['assignedRoomId' => $room->id])
        ->assertUnprocessable();
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->count())->toBe(1);
    expect(DB::table('reservation_booking_requests')->where('hotel_id', $hotel->id)->count())->toBe(1);
    $this->postJson($path.'/bookings', bookingPayload($type, $guest, 'request-0002'))
        ->assertCreated()->assertJsonPath('data.assignedRoomId', null);
    $this->postJson($path.'/bookings', array_replace(bookingPayload($type, $guest, 'request-0003'), [
        'checkIn' => $payload['checkOut'], 'checkOut' => '2026-12-04', 'assignedRoomId' => $room->id,
    ]))->assertCreated()->assertJsonPath('data.assignedRoomId', (string) $room->id);
});

it('does not allow room assignment when the booking creator lacks that delegated permission', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel(2);
    bookingAdmin($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    HotelMembership::query()->where('hotel_id', $hotel->id)->firstOrFail()
        ->update(['permission_overrides' => ['booking.create']]);
    $path = '/api/v1/hotels/'.$hotel->id;
    $room = DB::table('rooms')->where('hotel_id', $hotel->id)->value('id');
    $this->postJson($path.'/bookings', bookingPayload($type, $guest) + ['assignedRoomId' => $room])->assertForbidden();
    $this->postJson($path.'/bookings', bookingPayload($type, $guest))->assertCreated()->assertJsonPath('data.assignedRoomId', null);
});


it('adds a priced room to an existing booking atomically without changing the original folio', function (): void {
    config(['booking.dynamic_pricing_enabled' => false]);
    [$hotel, $type, $guest] = bookingTestHotel(3);
    bookingAdmin($hotel);
    $rate = DB::table('room_rate_plans')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'created_by' => auth()->id(),
        'name' => 'Additional room rate', 'nightly_minor' => 250000, 'currency' => 'PHP',
    ]);
    $today = now('Asia/Manila')->toImmutable()->startOfDay();
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $dates = ['checkIn' => $today->toDateString(), 'checkOut' => $today->addDay()->toDateString()];
    $original = $this->postJson($path, array_replace(bookingPayload($type, $guest), $dates, ['ratePlanId' => $rate]))
        ->assertCreated()->json('data.id');
    $this->getJson($path.'/'.$original.'/room-group')->assertOk()->assertJsonPath('data', null);
    $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)->where('reservation_record_id', $original)->first();
    $before = app(\App\Domain\Reservations\FolioAccountingService::class)->summaryFor($folio);
    $payload = $dates + ['idempotencyKey' => 'additional-room-1', 'roomTypeId' => $type->id,
        'ratePlanId' => $rate, 'expectedMinor' => 250000, 'currency' => 'PHP'];
    $endpoint = $path.'/'.$original.'/additional-rooms';
    $this->postJson($endpoint, array_replace($payload, ['expectedMinor' => 1]))->assertUnprocessable();
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->count())->toBe(1);
    $group = $this->postJson($endpoint, $payload)->assertCreated()->assertJsonPath('data.roomCount', 2)->json('data.id');
    $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('data.id', $group)->assertJsonPath('data.roomCount', 2);
    $this->getJson($path.'/'.$original.'/room-group')->assertOk()->assertJsonPath('data.id', $group);
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->count())->toBe(2);
    expect(app(\App\Domain\Reservations\FolioAccountingService::class)->summaryFor($folio))->toEqual($before);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reservation-records?grouped=1&per_page=1')
        ->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonCount(2, 'data.0.listOverview.rooms')
        ->assertJsonPath('data.0.listOverview.registeredGuests', 1)
        ->assertJsonPath('data.0.listOverview.amounts.0.totalMinor', 500000);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reservation-records?per_page=1')
        ->assertOk()->assertJsonPath('meta.total', 2);
});


it('allows delegated front desk staff to cancel directly without manager approval', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $id = $this->postJson($path, bookingPayload($type, $guest))->assertCreated()->json('data.id');
    $this->postJson($path.'/'.$id.'/cancel-direct')->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson($path.'/'.$id.'/cancel-direct')->assertOk()->assertJsonPath('data.alreadyCancelled', true);
    expect(DB::table('reservation_booking_events')->where('hotel_id', $hotel->id)->where('new_state', 'cancelled')->count())->toBe(1);
    $this->postJson($path, bookingPayload($type, $guest, 'request-0002'))->assertCreated();
});

it('does not allow a read-only token to cancel directly', function (): void {
    [$hotel, $type, $guest] = bookingTestHotel();
    bookingAdmin($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/bookings';
    $id = $this->postJson($path, bookingPayload($type, $guest))->assertCreated()->json('data.id');
    bookingAdmin($hotel, 'front_desk', ['hotel:read']);
    $this->postJson($path.'/'.$id.'/cancel-direct')->assertForbidden();
    expect(DB::table('reservation_records')->where('id', $id)->value('lifecycle_state'))->toBe('confirmed');
});
