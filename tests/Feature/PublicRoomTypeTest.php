<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

it('isolates room website profiles and manages private bucket photos without changing inventory', function (): void {
    config(['filesystems.room_type_photo_storage' => 'bucket']);
    Storage::fake('room-type-bucket');
    $hotel = Hotel::create(['name' => 'Gallery Hotel']);
    $other = Hotel::create(['name' => 'Other Gallery Hotel']);
    $room = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 3]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Other', 'max_occupancy' => 2]);
    $user = User::create(['name' => 'Gallery Admin', 'email' => 'gallery@example.test', 'password' => 'ExamplePassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    $path = '/api/v1/hotels/'.$hotel->id.'/room-types/'.$room->id.'/website';
    $this->getJson($path)->assertOk()->assertJsonPath('data.visible', false)->assertJsonPath('data.revision', 0);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/room-types/'.$foreign->id.'/website')->assertNotFound();
    $payload = ['revision' => 0, 'description' => 'Quiet room', 'amenities' => ['Wi-Fi'], 'bedConfiguration' => 'Queen bed',
        'maxAdults' => 2, 'maxChildren' => 1, 'displayOrder' => 1, 'visible' => true, 'photoOrder' => []];
    $this->putJson($path, array_replace($payload, ['maxChildren' => 2]))->assertUnprocessable();
    $this->putJson($path, $payload)->assertOk()->assertJsonPath('data.publicAccessEnabled', false)->assertJsonPath('data.revision', 1);
    $this->putJson($path, $payload)->assertConflict();
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jG1sAAAAASUVORK5CYII=';
    $id = $this->postJson($path.'/photos', ['revision' => 1, 'photo' => $png])->assertCreated()->json('data.coverPhotoId');
    $object = DB::table('room_type_public_photos')->where('id', $id)->first();
    Storage::disk('room-type-bucket')->assertExists($object->object_key);
    expect($object->photo_data)->toBe('');
    $this->getJson($path.'/photos/'.$id)->assertOk()->assertJsonPath('data', $png);
    $this->postJson($path.'/photos', ['revision' => 2, 'photo' => $png])->assertUnprocessable();
    $this->deleteJson($path.'/photos/'.$id, ['revision' => 2])->assertOk()->assertJsonPath('data.coverPhotoId', null);
    expect($room->refresh()->max_occupancy)->toBe(3);
    $this->getJson('/api/v1/public/hotels/example/room-types')->assertNotFound();
});
