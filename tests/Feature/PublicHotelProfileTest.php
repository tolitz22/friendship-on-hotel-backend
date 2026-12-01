<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function publicProfileActor(Hotel $hotel, string $role = 'admin'): User
{
    $user = User::create(['name' => 'Profile editor', 'email' => uniqid().'@example.test', 'password' => 'ExamplePassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    return $user;
}

function publicProfilePayload(): array
{
    return ['revision' => 0, 'slug' => 'demo-hotel', 'publicName' => 'Demo Hotel', 'description' => 'Welcome to our hotel.',
        'address' => 'Pampanga', 'contactEmail' => 'desk@example.test', 'contactPhone' => null,
        'checkInTime' => '14:00', 'checkOutTime' => '12:00', 'publicationReady' => true];
}

it('saves a separate public profile without exposing it or changing operational contact details', function (): void {
    $hotel = Hotel::create(['name' => 'Internal Hotel Name', 'contact_email' => 'internal@example.test']);
    publicProfileActor($hotel);
    $path = '/api/v1/hotels/'.$hotel->id.'/public-profile';
    $this->getJson($path)->assertOk()->assertJsonPath('data.revision', 0)->assertJsonPath('data.contactEmail', null);
    $this->putJson($path, publicProfilePayload())->assertOk()->assertJsonPath('data.slug', 'demo-hotel')
        ->assertJsonPath('data.publicationReady', true)->assertJsonPath('data.publicAccessEnabled', false)->assertJsonPath('data.revision', 1);
    expect($hotel->refresh()->contact_email)->toBe('internal@example.test');
    expect(DB::table('catalog_audit_logs')->where('hotel_id', $hotel->id)->count())->toBe(1);
    $this->getJson('/api/v1/public/hotels/demo-hotel')->assertNotFound();
    $this->putJson($path, publicProfilePayload())->assertConflict();
    $this->putJson($path, array_replace(publicProfilePayload(), ['revision' => 1, 'publicationReady' => false]))
        ->assertOk()->assertJsonPath('data.publicationReady', false)->assertJsonPath('data.revision', 2);
});

it('enforces unique slugs, validates readiness, and isolates hotel administration', function (): void {
    $one = Hotel::create(['name' => 'One']);
    $two = Hotel::create(['name' => 'Two']);
    publicProfileActor($one);
    $path = '/api/v1/hotels/'.$one->id.'/public-profile';
    $other = '/api/v1/hotels/'.$two->id.'/public-profile';
    $this->putJson($path, array_replace(publicProfilePayload(), ['slug' => 'API']))->assertUnprocessable();
    $this->putJson($path, array_replace(publicProfilePayload(), ['description' => null]))->assertUnprocessable();
    $this->putJson($path, publicProfilePayload())->assertOk();
    $this->getJson($other)->assertNotFound();
    $this->putJson($other, publicProfilePayload())->assertNotFound();
    publicProfileActor($two);
    $this->putJson($other, publicProfilePayload())->assertUnprocessable()->assertJsonValidationErrors('slug');
    publicProfileActor($two, 'front_desk');
    $this->getJson($other)->assertForbidden();
    $this->putJson($other, publicProfilePayload())->assertForbidden();
});
