<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureHotelPermission;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('updates hotel operational defaults without granting admin permissions or changing other hotels and custom roles', function (): void {
    $hotel = Hotel::create(['name'=>'Role defaults']);
    $other = Hotel::create(['name'=>'Other defaults']);
    $admin = User::create(['name'=>'Admin','email'=>'role-default-admin@example.test','password'=>'test-only-password']);
    $staff = User::create(['name'=>'Staff','email'=>'role-default-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    $member = HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    $otherMember = HotelMembership::create(['hotel_id'=>$other->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $base = '/api/v1/hotels/'.$hotel->id.'/staff';
    $path = $base.'/role-defaults/front_desk';
    $this->patchJson($base.'/role-defaults/admin',['permissions'=>[],'expectedRevision'=>0])->assertForbidden();
    $this->patchJson($path,['permissions'=>['staff.manage'],'expectedRevision'=>0])->assertUnprocessable();
    $this->patchJson($path,['permissions'=>['booking.create'],'expectedRevision'=>0])->assertUnprocessable();
    $this->patchJson($path,['permissions'=>['reservation.read'],'expectedRevision'=>0])->assertOk()->assertJsonPath('data.revision',1);
    $this->patchJson($path,['permissions'=>[],'expectedRevision'=>0])->assertStatus(409);
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe(['reservation.read']);
    expect(EnsureHotelPermission::effectiveForMembership($otherMember->fresh()))->toContain('booking.create');
    $id = $this->postJson($base.'/roles',['name'=>'Manager','baseRole'=>'front_desk','permissions'=>['reservation.read','guest.read']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe(['guest.read','reservation.read']);
    $this->patchJson($path,['permissions'=>[],'expectedRevision'=>1])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe(['guest.read','reservation.read']);
    $this->patchJson($base.'/'.$staff->id.'/custom-role',['customRoleId'=>null,'expectedCustomRoleId'=>$id,'expectedRole'=>'front_desk'])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe([]);
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->patchJson($path,['permissions'=>['reservation.read'],'expectedRevision'=>2])->assertForbidden();
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reservation-records')->assertForbidden();
});
