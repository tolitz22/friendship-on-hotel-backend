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

it('rejects restricted custom role reads before controller validation', function (): void {
    $hotel=Hotel::create(['name'=>'Restricted routes']);
    $admin=User::create(['name'=>'Admin','email'=>'granular-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'granular-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $base='/api/v1/hotels/'.$hotel->id;
    $id=$this->postJson($base.'/staff/roles',['name'=>'Bookings only','baseRole'=>'front_desk','permissions'=>['reservation.read']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    foreach (['/room-calendar','/room-type-availability','/reports/booking-forecast','/reservation-demand','/housekeeping-tasks','/maintenance-work-orders','/lost-found','/readiness/dashboard','/readiness/enforcement-policy/history'] as $path) {
        $this->getJson($base.$path)->assertForbidden();
    }
    $this->postJson($base.'/lost-found',[])->assertForbidden();
    $this->getJson($base.'/reservation-records')->assertOk();
});

it('separates booking cancellation, extensions, departure follow-up and no-show from other actions', function (): void {
    $hotel=Hotel::create(['name'=>'Action permissions']);
    $admin=User::create(['name'=>'Admin','email'=>'action-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'action-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $base='/api/v1/hotels/'.$hotel->id;
    $id=$this->postJson($base.'/staff/roles',['name'=>'Booking creator','baseRole'=>'front_desk','permissions'=>['reservation.read','guest.read','availability.read','booking.create','finance.read','booking.check_in','booking.check_out','booking.assign_room']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    foreach (['cancel-direct','extend-stay','departure-follow-up','no-show','additional-rooms','transfer-room'] as $action) {
        $this->postJson($base.'/bookings/999999/'.$action,[])->assertForbidden();
    }
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $this->patchJson($base.'/staff/roles/'.$id,['name'=>'Booking cancellation only','permissions'=>['reservation.read','booking.cancel'],'expectedRevision'=>1])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->postJson($base.'/bookings/999999/cancel-direct',[])->assertNotFound();
    $this->postJson($base.'/bookings',[])->assertForbidden();
});

it('separates payment collection, incidental charges and cashier operations', function (): void {
    $hotel=Hotel::create(['name'=>'Financial permissions']);
    $admin=User::create(['name'=>'Admin','email'=>'finance-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'finance-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $base='/api/v1/hotels/'.$hotel->id;
    $payload=['name'=>'Read only billing','baseRole'=>'front_desk','permissions'=>['finance.read','cashier.read']];
    $id=$this->postJson($base.'/staff/roles',$payload)->assertCreated()->json('data.id');
    $this->postJson($base.'/staff/roles',[...$payload,'name'=>'Void access','permissions'=>['finance.void']])->assertUnprocessable();
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    foreach (['/bookings/999999/consolidated-payments','/bookings/999999/incidental-charges','/cashier-shifts','/cashier-shifts/999999/close','/cashier-shifts/999999/recount','/bookings/999999/payment-records/999999/void'] as $path) {
        $this->postJson($base.$path,[])->assertForbidden();
    }
    $this->getJson($base.'/finance/night-audit-reconciliation')->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $this->patchJson($base.'/staff/roles/'.$id,['name'=>'Collection only','permissions'=>['finance.read','finance.collect'],'expectedRevision'=>1])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->postJson($base.'/bookings/999999/consolidated-payment-preview',[])->assertUnprocessable();
    $this->postJson($base.'/bookings/999999/incidental-charges',[])->assertForbidden();
});

it('delegates rate and inventory writes only through an explicit custom profile', function (): void {
    $hotel=Hotel::create(['name'=>'Rate permissions']);
    $admin=User::create(['name'=>'Admin','email'=>'rate-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'rate-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    $member=HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $base='/api/v1/hotels/'.$hotel->id;
    $this->postJson($base.'/rate-plans/999999/bulk-overrides',[])->assertForbidden();
    $this->postJson($base.'/inventory-blocks',[])->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $id=$this->postJson($base.'/staff/roles',['name'=>'Nightly rates only','baseRole'=>'front_desk','permissions'=>['rates.read','availability.read','rates.calendar','rates.daily_update']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->toContain('rates.daily_update');
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->postJson($base.'/rate-plans/999999/bulk-overrides',[])->assertUnprocessable();
    $this->patchJson($base.'/rate-plans/999999/base-rate',[])->assertForbidden();
    $this->postJson($base.'/rate-plans/999999/rules',[])->assertForbidden();
    $this->postJson($base.'/inventory-blocks',[])->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>null,'expectedCustomRoleId'=>$id,'expectedRole'=>'front_desk'])->assertOk();
    expect(EnsureHotelPermission::effectiveForMembership($member->fresh()))->not->toContain('rates.daily_update');
});

it('limits delegated report access to selected reports and prevents tax exports without export permission', function (): void {
    $hotel=Hotel::create(['name'=>'Reporting access']);
    $admin=User::create(['name'=>'Admin','email'=>'reports-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'reports-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    $base='/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->getJson($base.'/reports/occupancy-rates?from=2026-12-01&to=2026-12-02')->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $id=$this->postJson($base.'/staff/roles',['name'=>'Occupancy reader','baseRole'=>'front_desk','permissions'=>['reports.occupancy_rates']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->getJson($base.'/reports/occupancy-rates?from=2026-12-01&to=2026-12-02')->assertOk();
    foreach (['/reports/revenue-by-source','/reports/room-type-performance','/reports/arrivals-departures','/reports/complimentary-authorizations','/reports/website-conversion','/reports/booking-channel-analytics','/finance/tax-summary','/occupancy-coverage-report'] as $path) {
        $this->getJson($base.$path)->assertForbidden();
    }
    $this->postJson($base.'/finance/business-day/close',[])->assertForbidden();
});

it('allows contact edits without granting financial settings or staff administration', function (): void {
    $hotel=Hotel::create(['name'=>'Settings hotel']);
    $other=Hotel::create(['name'=>'Other settings hotel']);
    $admin=User::create(['name'=>'Admin','email'=>'settings-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Reception','email'=>'settings-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'front_desk','is_active'=>true]);
    $base='/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->patchJson($base,['name'=>'Denied'])->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $id=$this->postJson($base.'/staff/roles',['name'=>'Contact editor','baseRole'=>'front_desk','permissions'=>['settings.general_edit']])->assertCreated()->json('data.id');
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'front_desk'])->assertOk();
    Sanctum::actingAs($staff,['hotel:read','booking:write']);
    $this->patchJson($base,['name'=>'Updated property'])->assertOk();
    $this->patchJson($base,['name'=>'Do not save','requireIndependentPaymentReview'=>false])->assertForbidden();
    expect($hotel->fresh()->name)->toBe('Updated property');
    $this->putJson($base.'/logo',['logo'=>null])->assertForbidden();
    $this->postJson($base.'/room-types',[])->assertForbidden();
    $this->putJson($base.'/online-booking-settings',[])->assertForbidden();
    $this->postJson($base.'/staff/roles',[])->assertForbidden();
    $this->patchJson('/api/v1/hotels/'.$other->id,['name'=>'Denied'])->assertNotFound();
    Sanctum::actingAs($staff,['hotel:read']);
    $this->patchJson($base,['name'=>'Denied'])->assertForbidden();
});

it('supports cross-role report grants, dashboard filtering and safe deletion with durable history', function (): void {
    $hotel=Hotel::create(['name'=>'Flexible roles']);
    $admin=User::create(['name'=>'Admin','email'=>'flex-admin@example.test','password'=>'test-only-password']);
    $staff=User::create(['name'=>'Housekeeping','email'=>'flex-staff@example.test','password'=>'test-only-password']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$staff->id,'role'=>'housekeeping','is_active'=>true]);
    $base='/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $payload=['name'=>'Housekeeping analyst','baseRole'=>'housekeeping','permissions'=>['reports.occupancy_rates','dashboard.arrivals']];
    $id=$this->postJson($base.'/staff/roles',$payload)->assertCreated()->json('data.id');
    $this->postJson($base.'/staff/roles',[...$payload,'name'=>'Forbidden elevation','permissions'=>['settings.roles_manage']])->assertUnprocessable();
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>$id,'expectedCustomRoleId'=>null,'expectedRole'=>'housekeeping'])->assertOk();
    $this->deleteJson($base.'/staff/roles/'.$id,['expectedRevision'=>1])->assertConflict();
    Sanctum::actingAs($staff,['hotel:read']);
    $this->getJson($base.'/staff-dashboard')->assertOk()->assertJsonStructure(['data'=>['metrics'=>['arrivals']]])->assertJsonMissingPath('data.metrics.occupiedRooms');
    $this->getJson($base.'/reports/occupancy-rates?from=2026-12-01&to=2026-12-02')->assertOk();
    $this->getJson($base.'/reports/revenue-by-source')->assertForbidden();
    $this->postJson($base.'/bookings',[])->assertForbidden();
    Sanctum::actingAs($admin,['hotel:read','hotel:write']);
    $this->patchJson($base.'/staff/'.$staff->id.'/custom-role',['customRoleId'=>null,'expectedCustomRoleId'=>$id,'expectedRole'=>'housekeeping'])->assertOk();
    $this->deleteJson($base.'/staff/roles/'.$id,['expectedRevision'=>2])->assertConflict();
    $this->deleteJson($base.'/staff/roles/'.$id,['expectedRevision'=>1])->assertOk();
    $this->getJson($base.'/staff/roles/history')->assertOk()->assertJsonFragment(['action'=>'deleted','roleId'=>$id]);
});
