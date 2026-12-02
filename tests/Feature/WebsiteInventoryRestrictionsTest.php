<?php

declare(strict_types=1);

use App\Domain\Reservations\RoomInventoryService;
use App\Domain\Reservations\StayPeriod;
use App\Domain\Reservations\WebsiteInventoryService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('protects a website allocation without blocking front desk inventory and enforces itinerary restrictions', function (): void {
    $hotel = Hotel::create(['name' => 'Inventory fixture', 'timezone' => 'Asia/Manila']);
    $other = Hotel::create(['name' => 'Other fixture']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Foreign', 'max_occupancy' => 2]);
    for ($i = 1; $i <= 5; $i++) {
        Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => (string) $i]);
    }
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $date = now('Asia/Manila')->addDays(2)->toDateString();
    $departure = now('Asia/Manila')->addDays(3)->toDateString();
    $later = now('Asia/Manila')->addDays(4)->toDateString();
    $stay = new StayPeriod($date, $departure);
    $service = app(WebsiteInventoryService::class);
    $defaults = WebsiteInventoryService::DEFAULTS;
    $url = '/api/v1/hotels/'.$hotel->id.'/website-inventory/room-types/'.$type->id;
    $update = ['from' => $date, 'to' => $date, 'expectedRevisions' => [$date => 0],
        'rules' => [...$defaults, 'websiteLimit' => 2, 'staffReserve' => 2]];
    $this->putJson($url, $update)->assertOk()->assertJsonPath('data.days.0.websiteCapacity', 2);
    $guest = $hotel->guests()->create(['first_name' => 'Fixture', 'last_name' => 'Guest']);
    DB::table('reservation_records')->insert(['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'guest_id' => $guest->id, 'reference' => 'WEB-FIXTURE', 'booking_source' => 'website',
        'check_in' => $date, 'check_out' => $departure, 'lifecycle_state' => 'confirmed']);
    $hold = (string) Str::uuid();
    DB::table('online_booking_holds')->insert(['id' => $hold, 'hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'check_in' => $date, 'check_out' => $departure, 'status' => 'held', 'expires_at' => now()->addMinutes(15),
        'checkout_secret_hash' => str_repeat('a',64), 'quote_token_hash' => str_repeat('b',64), 'quote_snapshot' => '{}']);
    expect($service->canBook($hotel, $type->id, $stay))->toBeFalse();
    expect(app(RoomInventoryService::class)->availability($hotel, $type->id, $stay)['canBook'])->toBeTrue();
    $this->getJson($url.'?from='.$date.'&to='.$date)->assertOk()
        ->assertJsonPath('data.days.0.websiteRemaining', 0)->assertJsonPath('data.days.0.remaining', 3);
    DB::table('online_booking_holds')->where('id', $hold)->update(['expires_at' => now()->subMinute()]);
    expect($service->canBook($hotel, $type->id, $stay))->toBeTrue();
    $this->putJson($url, [...$update, 'expectedRevisions' => [$date => 1], 'rules' => [...$defaults, 'closedArrival' => true]])->assertOk();
    expect($service->canBook($hotel, $type->id, $stay))->toBeFalse();
    $this->putJson($url, [...$update, 'expectedRevisions' => [$date => 2], 'rules' => [...$defaults, 'minNights' => 2]])->assertOk();
    expect($service->canBook($hotel, $type->id, $stay))->toBeFalse();
    expect($service->canBook($hotel, $type->id, new StayPeriod($date, $later)))->toBeTrue();
    $this->putJson($url, [...$update, 'expectedRevisions' => [$date => 3], 'rules' => [...$defaults, 'maxNights' => 1]])->assertOk();
    expect($service->canBook($hotel, $type->id, new StayPeriod($date, $later)))->toBeFalse();
    $this->putJson($url, ['from' => $departure, 'to' => $departure, 'expectedRevisions' => [$departure => 0],
        'rules' => [...$defaults, 'closedDeparture' => true]])->assertOk();
    expect($service->canBook($hotel, $type->id, $stay))->toBeFalse();
    $today = now('Asia/Manila')->toDateString();
    $this->putJson($url, ['from' => $today, 'to' => $today, 'expectedRevisions' => [$today => 0],
        'rules' => [...$defaults, 'sameDayCutoff' => '00:00']])->assertOk();
    expect($service->canBook($hotel, $type->id, new StayPeriod($today, $date)))->toBeFalse();
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/website-inventory/room-types/'.$foreign->id.'?from='.$date.'&to='.$date)->assertNotFound();
    $this->getJson('/api/v1/hotels/'.$other->id.'/website-inventory/room-types/'.$foreign->id.'?from='.$date.'&to='.$date)->assertNotFound();
});
