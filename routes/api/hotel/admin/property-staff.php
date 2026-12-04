<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HotelController;
use App\Http\Controllers\Api\HotelStaffController;
use App\Http\Controllers\Api\StaffInvitationController;
use App\Http\Controllers\Api\OperationalExceptionsController;
use Illuminate\Support\Facades\Route;



Route::get('/operational-exceptions', OperationalExceptionsController::class)->middleware('hotel.permission:settings.audit');
Route::get('/business-audit', \App\Http\Controllers\Api\BusinessAuditController::class)->middleware('throttle:60,1')->middleware('hotel.permission:settings.audit');
Route::get('/subscription-capacity', \App\Http\Controllers\Api\HotelSubscriptionCapacityController::class)->middleware('throttle:30,1,pms-hotel-capacity');
Route::get('/staff', [HotelStaffController::class, 'index'])->middleware('hotel.permission:staff.manage');
Route::get('/staff/permissions', [HotelStaffController::class, 'permissions'])->middleware('hotel.permission:settings.roles_manage');
Route::get('/staff/invitations', [StaffInvitationController::class, 'index'])->middleware('hotel.permission:staff.manage');
Route::post('/staff/invitations', [StaffInvitationController::class, 'store'])->middleware('throttle:10,1')->middleware('hotel.permission:staff.manage');
Route::patch('/staff/invitations/{invitation}/revoke', [StaffInvitationController::class, 'revoke'])->whereNumber('invitation')->middleware('hotel.permission:staff.manage');
Route::get('/staff/history', [HotelStaffController::class, 'history'])->middleware('hotel.permission:staff.manage');
Route::post('/staff/create-account', [HotelStaffController::class, 'createAccount'])->middleware('throttle:5,1')->middleware('hotel.permission:staff.manage');
Route::post('/staff', [HotelStaffController::class, 'attach'])->middleware('hotel.permission:staff.manage');
Route::patch('/staff/{userId}', [HotelStaffController::class, 'update'])->whereNumber('userId')->middleware('hotel.permission:staff.manage');

Route::get('/staff/roles', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'index'])->middleware('hotel.permission:settings.roles_manage');
Route::post('/staff/roles', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'store'])->middleware('hotel.permission:settings.roles_manage');
Route::patch('/staff/roles/{roleId}', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'update'])->whereNumber('roleId')->middleware('hotel.permission:settings.roles_manage');
Route::patch('/staff/{userId}/custom-role', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'assign'])->whereNumber('userId')->middleware('hotel.permission:settings.roles_manage');

Route::get('/staff/roles/history', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'history'])->middleware('hotel.permission:settings.roles_manage');
Route::delete('/staff/roles/{roleId}', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'destroy'])->whereNumber('roleId')->middleware('hotel.permission:settings.roles_manage');

Route::patch('/staff/role-defaults/{baseRole}', [\App\Http\Controllers\Api\HotelRoleDefaultController::class, 'update'])->middleware('hotel.permission:settings.roles_manage');

Route::get('/staff/role-defaults/history', [\App\Http\Controllers\Api\HotelRoleDefaultController::class, 'history'])->middleware('hotel.permission:settings.roles_manage');
Route::delete('/staff/role-defaults/{baseRole}', [\App\Http\Controllers\Api\HotelRoleDefaultController::class, 'retire'])->middleware('hotel.permission:settings.roles_manage');
Route::post('/staff/role-defaults/{baseRole}/restore', [\App\Http\Controllers\Api\HotelRoleDefaultController::class, 'restore'])->middleware('hotel.permission:settings.roles_manage');
