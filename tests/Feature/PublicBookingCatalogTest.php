<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\RoomType;
use App\Models\Room;
use App\Models\User;
use App\Models\HotelMembership;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('gates the public catalog and returns a scoped expiring tax-inclusive quote without holding stock', function (): void {
    $hotel = Hotel::create(['name' => 'Private Name', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other Hotel']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 3]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Private', 'max_occupancy' => 2]);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $user = User::create(['name' => 'Catalog Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    $rate = DB::table('room_rate_plans')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'name' => 'Internal Rate', 'nightly_minor' => 250000, 'currency' => 'PHP', 'created_by' => $user->id]);
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'demo-catalog', 'public_name' => 'Public Name', 'publication_ready' => true]);
    DB::table('room_type_public_profiles')->insert(['room_type_id' => $type->id, 'description' => 'Deluxe', 'bed_configuration' => 'Queen', 'max_adults' => 2, 'max_children' => 1, 'visible' => true]);
    $staff = '/api/v1/hotels/'.$hotel->id.'/online-booking-preview';
    $public = '/api/v1/public/hotels/demo-catalog';
    $this->getJson($public)->assertNotFound();
    $this->putJson($staff.'/room-types/'.$foreign->id.'/rate', ['ratePlanId' => $rate])->assertNotFound();
    $this->putJson($staff.'/room-types/'.$type->id.'/rate', ['ratePlanId' => $rate])->assertOk();
    $input = ['checkIn' => now($hotel->timezone ?: 'Asia/Manila')->addDays(2)->toDateString(),
        'checkOut' => now($hotel->timezone ?: 'Asia/Manila')->addDays(3)->toDateString(), 'adults' => 2, 'children' => 1];
    $this->getJson($staff.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', true);
    $quote = [...$input, 'roomTypeId' => $type->id, 'paymentChoice' => 'hotel'];
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/rate-plans/'.$rate.'/booking-policies', [
        'expectedVersion' => 0, 'depositKind' => 'none', 'depositValue' => 0, 'freeCancelDays' => 2,
        'lateCancelKind' => 'none', 'lateCancelValue' => 0, 'noShowKind' => 'none', 'noShowValue' => 0, 'reason' => 'Website test',
    ])->assertCreated();
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    DB::table('financial_tax_policies')->insert(['hotel_id' => $hotel->id, 'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200, 'effective_from' => $input['checkIn'], 'status' => 'approved']);
    $settings = [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0, 'activationRequested' => true, 'paymentMode' => 'online_required', 'advanceKind' => 'percent', 'advanceValue' => 5000, 'securityDepositMinor' => 50000];
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', $settings)->assertOk();
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    $quote['paymentChoice'] = 'online';
    $token = $this->postJson($staff.'/quotes', $quote)->assertOk()->assertJsonPath('data.roomTotalMinor', 280000)
        ->assertJsonPath('data.advanceMinor', 140000)->assertJsonPath('data.dueAtHotelMinor', 190000)
        ->assertJsonPath('data.inventoryHeld', false)->json('data.quoteToken');
    expect(json_decode(Crypt::decryptString($token), true)['purpose'])->toBe('staff_preview');
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $other->id]);
    $this->getJson($public)->assertNotFound();
    config(['booking.public_catalog_hotel_ids' => (string) $hotel->id]);
    $this->getJson($public)->assertOk()->assertJsonPath('data.name', 'Public Name')->assertJsonMissingPath('data.hotelId');
    $this->getJson($public.'/room-types')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.ratePlanId');
    $publicToken = $this->postJson($public.'/quotes', $quote)->assertOk()->assertJsonPath('data.bookingEnabled', false)->json('data.quoteToken');
    expect(json_decode(Crypt::decryptString($publicToken), true)['purpose'])->toBe('public_quote');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_entries')->count())->toBe(0);
});
