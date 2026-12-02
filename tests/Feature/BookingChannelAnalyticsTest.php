<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('reports hotel-scoped channel cohorts, cancellation rates and empty conversion honestly', function (): void {
    $hotel = Hotel::create(['name' => 'Analytics', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other']);
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    foreach ([[$hotel, 'phone', 'confirmed', '2026-11-30 16:00:00'],
        [$hotel, 'direct', 'cancelled', '2026-12-01 01:00:00'],
        [$hotel, 'agoda', 'no_show', '2026-12-01 01:00:00'],
        [$hotel, 'website', 'confirmed', '2026-12-01 16:00:00'],
        [$other, 'direct', 'confirmed', '2026-12-01 01:00:00']] as $i => [$property, $source, $state, $created]) {
        $type = RoomType::create(['hotel_id' => $property->id, 'name' => 'Room '.$i, 'max_occupancy' => 2]);
        DB::table('reservation_records')->insert(['hotel_id' => $property->id, 'room_type_id' => $type->id,
            'reference' => 'AN-'.$i, 'check_in' => '2026-12-02', 'check_out' => '2026-12-03',
            'booking_source' => $source, 'lifecycle_state' => $state, 'created_at' => $created, 'updated_at' => $created]);
    }
    $url = '/api/v1/hotels/'.$hotel->id.'/reports/booking-channel-analytics?from=2026-12-01&to=2026-12-01';
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.channels.0.bookings', 2)
        ->assertJsonPath('data.channels.0.cancelled', 1)
        ->assertJsonPath('data.channels.0.cancellationRate', 50)
        ->assertJsonPath('data.channels.0.averageBookingValueMinor', null)
        ->assertJsonPath('data.channels.2.bookings', 0)
        ->assertJsonPath('data.channels.3.noShows', 1)
        ->assertJsonPath('data.website.checkoutConversionRate', null)
        ->assertJsonPath('data.website.visitorConversionRate', null);
    $this->getJson('/api/v1/hotels/'.$other->id.'/reports/booking-channel-analytics?from=2026-12-01&to=2026-12-01')->assertForbidden();
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reports/booking-channel-analytics?from=2026-12-02&to=2026-12-01')->assertUnprocessable();
});
