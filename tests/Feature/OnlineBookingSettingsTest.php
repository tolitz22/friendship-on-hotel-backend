<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function onlineBookingSettingsActor(Hotel $hotel, string $role = 'admin'): void
{
    $user = User::create(['name' => 'Channel Settings', 'email' => uniqid().'@example.test', 'password' => 'ExamplePassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
}

it('stores immutable hotel policy revisions without enabling public booking', function (): void {
    $hotel = Hotel::create(['name' => 'Online Hotel', 'currency' => 'PHP']);
    onlineBookingSettingsActor($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/online-booking-settings';
    $this->getJson($path)->assertOk()->assertJsonPath('data.revision', 0)->assertJsonPath('data.publicBookingEnabled', false);
    $input = [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0, 'activationRequested' => true,
        'paymentMode' => 'online_required', 'advanceKind' => 'percent', 'advanceValue' => 2500];
    $this->putJson($path, $input)->assertOk()->assertJsonPath('data.revision', 1)
        ->assertJsonPath('data.activationRequested', true)->assertJsonPath('data.publicBookingEnabled', false);
    $this->putJson($path, $input)->assertConflict();
    $this->putJson($path, [...$input, 'revision' => 1, 'advanceValue' => 5000])->assertOk()->assertJsonPath('data.revision', 2);
    $rows = DB::table('online_booking_policy_versions')->where('hotel_id', $hotel->id)->orderBy('revision')->get();
    expect($rows)->toHaveCount(2);
    expect(json_decode($rows[0]->settings, true)['advanceValue'])->toBe(2500);
    $this->getJson('/api/v1/public/hotels/example/policies')->assertNotFound();
});

it('rejects contradictory payments, invalid limits and other hotel access', function (): void {
    $hotel = Hotel::create(['name' => 'Settings Hotel']);
    $other = Hotel::create(['name' => 'Other Settings Hotel']);
    onlineBookingSettingsActor($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/online-booking-settings';
    $input = [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0];
    $this->putJson($path, [...$input, 'minimumLeadDays' => 10, 'maximumLeadDays' => 5])->assertUnprocessable();
    $this->putJson($path, [...$input, 'maximumNights' => 32])->assertUnprocessable();
    $this->putJson($path, [...$input, 'paymentMode' => 'online_required'])->assertUnprocessable();
    $this->putJson($path, [...$input, 'advanceKind' => 'fixed', 'advanceValue' => 50000])->assertUnprocessable();
    $this->putJson($path, [...$input, 'paymentMode' => 'guest_choice', 'advanceKind' => 'percent', 'advanceValue' => 10001])->assertUnprocessable();
    $this->getJson('/api/v1/hotels/'.$other->id.'/online-booking-settings')->assertNotFound();
    onlineBookingSettingsActor($hotel, 'front_desk');
    $this->putJson($path, $input)->assertForbidden();
    expect(DB::table('online_booking_policy_versions')->count())->toBe(0);
});
