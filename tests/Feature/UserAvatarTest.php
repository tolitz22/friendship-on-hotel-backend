<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

it('lets active staff manage only their own private avatar', function (): void {
    Storage::fake('room-type-bucket');
    $staff = User::create(['name'=>'Staff','email'=>'avatar-staff@example.test','password'=>'safe-test-password']);
    $other = User::create(['name'=>'Other','email'=>'avatar-other@example.test','password'=>'safe-test-password']);
    $url = '/api/v1/auth/me/avatar';
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $this->getJson($url)->assertUnauthorized();
    Sanctum::actingAs($staff, ['hotel:read']);
    $this->getJson($url)->assertOk()->assertJsonPath('data', null);
    $this->putJson($url,['userId'=>(string)$other->id,'avatar'=>$png])->assertForbidden();
    $this->putJson($url,['userId'=>(string)$staff->id,'avatar'=>$png])->assertOk()->assertJsonPath('data',$png);
    $saved = $staff->fresh();
    expect($saved->avatar_object_key)->toStartWith('users/'.$staff->id.'/avatars/');
    Storage::disk('room-type-bucket')->assertExists($saved->avatar_object_key);
    expect($other->fresh()->avatar_object_key)->toBeNull();
    $this->getJson($url)->assertOk()->assertJsonPath('data',$png)->assertJsonPath('userId',(string)$staff->id);
    $this->putJson($url,['userId'=>(string)$staff->id,'avatar'=>'data:image/png;base64,AAAA'])->assertUnprocessable();
    $this->putJson($url,['userId'=>(string)$staff->id,'avatar'=>$png])->assertOk();
    expect($staff->fresh()->avatar_object_key)->toBe($saved->avatar_object_key);
    $this->putJson($url,['userId'=>(string)$staff->id,'avatar'=>null])->assertOk()->assertJsonPath('data',null);
    expect($staff->fresh()->avatar_object_key)->toBeNull();
    $this->getJson($url)->assertOk()->assertJsonPath('data',null);
});

it('does not report a successful avatar when bucket storage fails', function (): void {
    $staff = User::create(['name'=>'Staff','email'=>'avatar-fail@example.test','password'=>'safe-test-password']);
    Sanctum::actingAs($staff, ['hotel:read']);
    Storage::shouldReceive('disk')->with('room-type-bucket')->andThrow(new RuntimeException('unavailable'));
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $this->putJson('/api/v1/auth/me/avatar',['userId'=>(string)$staff->id,'avatar'=>$png])->assertStatus(503);
    expect($staff->fresh()->avatar_object_key)->toBeNull();
});
