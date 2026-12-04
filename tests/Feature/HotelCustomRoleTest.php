<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use App\Http\Middleware\EnsureHotelPermission;
use Laravel\Sanctum\Sanctum;

it('shares restricted roles safely across members and rejects cross hotel access', function (): void {
    $hotel=Hotel::create(['name'=>'Shared roles']);
    $other=Hotel::create(['name'=>'Other property']);
    $admin=User::create(['name'=>'Role Admin','email'=>'custom-admin@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$other->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    $members=collect(['first','second'])->map(function ($name) use ($hotel) {
        $user=User::create(['name'=>$name,'email'=>"custom-{$name}@example.test",'password'=>'test-only-password']);
        return HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$user->id,'role'=>'front_desk','is_active'=>true]);
    });
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $base='/api/v1/hotels/'.$hotel->id.'/staff';
    $payload=['name'=>'Reception limited','baseRole'=>'front_desk','permissions'=>['reservation.read']];
    $id=$this->postJson($base.'/roles',$payload)->assertCreated()->json('data.id');
    $this->postJson($base.'/roles',$payload)->assertUnprocessable();
    $this->postJson($base.'/roles',[...$payload,'name'=>'Elevated','permissions'=>['staff.manage']])->assertUnprocessable();
    $this->patchJson('/api/v1/hotels/'.$other->id.'/staff/roles/'.$id,['name'=>'Other','permissions'=>[],'expectedRevision'=>1])->assertNotFound();
    foreach ($members as $member) {
        $this->patchJson($base.'/'.$member->user_id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
        expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe(['reservation.read']);
    }
    $this->patchJson($base.'/roles/'.$id,['name'=>'Reception limited','permissions'=>[],'expectedRevision'=>1])->assertOk();
    $this->patchJson($base.'/roles/'.$id,['name'=>'Stale','permissions'=>[],'expectedRevision'=>1])->assertStatus(409);
    foreach ($members as $member) expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe([]);
    $member=$members->first();
    $this->patchJson($base.'/'.$member->user_id.'/custom-role',['customRoleId'=>null,'expectedCustomRoleId'=>$id,'expectedRole'=>'front_desk'])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toBe([]);
});
