<?php

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('allows property admins to configure contact details and room catalog', function (): void {
    $admin = User::create(['name'=>'Admin','email'=>'owner@example.test','password'=>'safe-example-password']);
    $hotel = Hotel::create(['name'=>'Demo']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin']);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);

    $this->patchJson('/api/v1/hotels/'.$hotel->id, [
        'name'=>'Updated Demo','address'=>'Example Test Address','contactEmail'=>'team@example.test'
    ])->assertOk()->assertJsonPath('data.name','Updated Demo');

    $type = $this->postJson('/api/v1/hotels/'.$hotel->id.'/room-types', [
        'name'=>'Standard','maxOccupancy'=>2,
    ])->assertCreated()->json('data');

    $this->postJson('/api/v1/hotels/'.$hotel->id.'/rooms', [
        'roomTypeId'=>$type['id'],'number'=>'201','floor'=>2,
    ])->assertCreated()->assertJsonPath('data.roomTypeName','Standard');
});

it('rejects cross-property room type assignment and duplicates', function (): void {
    $admin = User::create(['name'=>'Admin','email'=>'owner2@example.test','password'=>'safe-example-password']);
    $first = Hotel::create(['name'=>'Hotel One']);
    $second = Hotel::create(['name'=>'Hotel Two']);
    HotelMembership::create(['hotel_id'=>$first->id,'user_id'=>$admin->id,'role'=>'admin']);
    $type = RoomType::create(['hotel_id'=>$second->id,'name'=>'Different','max_occupancy'=>2]);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);

    $this->postJson('/api/v1/hotels/'.$first->id.'/rooms', [
        'roomTypeId'=>$type->id,'number'=>'101','floor'=>1,
    ])->assertUnprocessable();

    $this->postJson('/api/v1/hotels/'.$first->id.'/room-types', [
        'name'=>'Standard','maxOccupancy'=>2,
    ])->assertCreated();
    $this->postJson('/api/v1/hotels/'.$first->id.'/room-types', [
        'name'=>'Standard','maxOccupancy'=>2,
    ])->assertUnprocessable();
});

it('denies writes without hotel admin membership or a write-capable token', function (): void {
    $user = User::create(['name'=>'Desk','email'=>'desk@example.test','password'=>'safe-example-password']);
    $hotel = Hotel::create(['name'=>'Demo']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$user->id,'role'=>'front_desk']);
    Sanctum::actingAs($user,['hotel:read']);

    $this->postJson('/api/v1/hotels/'.$hotel->id.'/room-types', [
        'name'=>'Standard','maxOccupancy'=>2,
    ])->assertForbidden();
});


it('writes hotel logos to private object storage while preserving legacy reads and authorization', function (): void {
    \Illuminate\Support\Facades\Storage::fake('room-type-bucket');
    $admin = User::create(['name'=>'Brand Admin','email'=>'brand-admin@example.test','password'=>'safe-example-password']);
    $hotel = Hotel::create(['name'=>'Brand Hotel']);
    $other = Hotel::create(['name'=>'Other Brand Hotel']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin']);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $hotel->logo_data = $png;
    $hotel->save();
    $url = '/api/v1/hotels/'.$hotel->id.'/logo';
    $this->getJson($url)->assertOk()->assertJsonPath('data',$png);
    $this->putJson($url,['logo'=>$png])->assertOk()->assertJsonPath('data',$png);
    $saved = $hotel->fresh();
    expect($saved->logo_data)->toBeNull();
    expect($saved->logo_object_key)->toStartWith('hotels/'.$hotel->id.'/branding/');
    expect($saved->logo_hash)->toBe(hash('sha256',$png));
    \Illuminate\Support\Facades\Storage::disk('room-type-bucket')->assertExists($saved->logo_object_key);
    $this->getJson($url)->assertOk()->assertJsonPath('data',$png);
    $this->putJson($url,['logo'=>$png])->assertOk();
    expect($hotel->fresh()->logo_object_key)->toBe($saved->logo_object_key);
    $this->putJson($url,['logo'=>'data:image/png;base64,AAAA'])->assertUnprocessable();
    // Preserve the membership middleware's anti-enumeration contract.
    $this->getJson('/api/v1/hotels/'.$other->id.'/logo')->assertNotFound();
    $this->putJson('/api/v1/hotels/'.$other->id.'/logo',['logo'=>$png])->assertNotFound();
    $this->putJson($url,['logo'=>null])->assertOk()->assertJsonPath('data',null);
    expect($hotel->fresh()->logo_object_key)->toBeNull();
    $this->getJson($url)->assertOk()->assertJsonPath('data',null);
});

it('does not replace an existing logo when object storage writes fail', function (): void {
    $admin = User::create(['name'=>'Brand Admin','email'=>'brand-failure@example.test','password'=>'safe-example-password']);
    $hotel = Hotel::create(['name'=>'Brand Hotel']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin']);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $hotel->logo_data = $png;
    $hotel->save();
    \Illuminate\Support\Facades\Storage::shouldReceive('disk')->with('room-type-bucket')->andThrow(new \RuntimeException('unavailable'));
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/logo',['logo'=>$png])->assertStatus(503);
    expect($hotel->fresh()->logo_data)->toBe($png);
    expect($hotel->fresh()->logo_object_key)->toBeNull();
});
