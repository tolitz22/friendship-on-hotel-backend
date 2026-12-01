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
    expect(PersonalAccessToken::count())->toBe(0);
});
