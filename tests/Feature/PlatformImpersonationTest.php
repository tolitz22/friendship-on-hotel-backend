<?php

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

it('restricts a browser support session to read-only access to one hotel and restores the operator', function (): void {
    config()->set('spa_auth.enabled', true);
    config()->set('sanctum.stateful', ['localhost:5173']);
    config()->set('platform.impersonation_enabled', true);
    $actor = User::create(['name'=>'Operator','email'=>'operator@example.test','password'=>'OperatorPassword123!']);
    $staff = User::create(['name'=>'Staff','email'=>'staff@example.test','password'=>'StaffPassword123!']);
    $hotel = Hotel::create(['name'=>'Demo']);
    $other = Hotel::create(['name'=>'Other']);
    foreach ([$hotel, $other] as $property) {
        HotelMembership::create(['hotel_id'=>$property->id,'user_id'=>$staff->id,'role'=>'admin','is_active'=>true]);
    }
    config()->set('platform.admin_ids', [(string) $actor->id]);
    $this->withHeaders(['Origin'=>'http://localhost:5173','Referer'=>'http://localhost:5173/'])
        ->postJson('/api/v1/auth/spa-login', ['email'=>$actor->email,'password'=>'OperatorPassword123!'])->assertOk();
    $this->postJson('/api/v1/platform/impersonation/start', ['hotelId'=>$hotel->id,'userId'=>$staff->id,'reason'=>'Support ticket','password'=>'wrong'])->assertUnprocessable();
    $this->postJson('/api/v1/platform/impersonation/start', ['hotelId'=>$hotel->id,'userId'=>$staff->id,'reason'=>'Support ticket','password'=>'OperatorPassword123!'])->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id',(string)$staff->id)
        ->assertJsonPath('data.platformAdmin',false)->assertJsonCount(1,'data.hotels')->assertJsonPath('data.impersonation.readOnly',true);
    $this->getJson('/api/v1/platform/hotels')->assertForbidden();
    $this->getJson('/api/v1/hotels/'.$other->id.'/staff')->assertNotFound();
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/guests', [])->assertForbidden();
    $this->postJson('/api/v1/auth/impersonation/stop')->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id',(string)$actor->id)->assertJsonPath('data.platformAdmin',true);
    expect(DB::table('platform_impersonations')->where('end_reason','exited')->count())->toBe(1);
    $audit = DB::table('platform_impersonations')->where('end_reason', 'exited')->first();
    expect(\Illuminate\Support\Carbon::parse($audit->started_at)->diffInSeconds(\Illuminate\Support\Carbon::parse($audit->expires_at)))->toEqual(1800)
        ->and($audit->ended_at)->not->toBeNull();
    expect(PersonalAccessToken::count())->toBe(0);
});

it('exchanges a bearer operator token for restricted support access and requires the operator password to restore', function (): void {
    config()->set('platform.impersonation_enabled', true);
    $actor = User::create(['name'=>'Bearer Operator','email'=>'bearer-operator@example.test','password'=>'OperatorPassword123!']);
    $staff = User::create(['name'=>'Bearer Staff','email'=>'bearer-staff@example.test','password'=>'StaffPassword123!']);
    $hotel = Hotel::create(['name'=>'Support Property']);
    $other = Hotel::create(['name'=>'Other Property']);
    foreach ([$hotel, $other] as $property) {
        HotelMembership::create(['hotel_id'=>$property->id,'user_id'=>$staff->id,'role'=>'admin','is_active'=>true]);
    }
    config()->set('platform.admin_ids', [(string) $actor->id]);
    $original = $actor->createToken('hotel-pms', ['hotel:read']);
    $this->withToken($original->plainTextToken)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.impersonationEnabled',true);
    Auth::forgetGuards();
    $start = $this->withToken($original->plainTextToken)->postJson('/api/v1/platform/impersonation/start', ['hotelId'=>$hotel->id,'userId'=>$staff->id,'reason'=>'Support ticket','password'=>'OperatorPassword123!'])->assertOk()->assertJsonPath('data.authMode','bearer');
    $support = $start->json('data.token');
    expect(PersonalAccessToken::find($original->accessToken->id))->toBeNull();
    Auth::forgetGuards();
    $this->withToken($support)->getJson('/api/v1/auth/me')->assertOk()->assertJsonCount(1,'data.hotels')->assertJsonPath('data.impersonation.authMode','bearer');
    Auth::forgetGuards();
    $this->getJson('/api/v1/hotels/'.$other->id.'/staff')->assertNotFound();
    Auth::forgetGuards();
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/guests', [])->assertForbidden();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/impersonation/stop', ['password'=>'wrong'])->assertUnprocessable();
    Auth::forgetGuards();
    $restored = $this->postJson('/api/v1/auth/impersonation/stop', ['password'=>'OperatorPassword123!'])->assertOk()->json('data.token');
    Auth::forgetGuards();
    $this->withToken($support)->getJson('/api/v1/auth/me')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($restored)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.platformAdmin',true);
});
