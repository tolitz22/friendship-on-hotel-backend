<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HotelController;
use App\Http\Controllers\Api\HotelStaffController;
use App\Http\Controllers\Api\StaffInvitationController;
use App\Http\Controllers\Api\OperationalExceptionsController;
use Illuminate\Support\Facades\Route;

Route::patch('/', [HotelController::class, 'update']);
Route::put('/logo', [HotelController::class, 'updateLogo'])->middleware('throttle:10,1');
Route::get('/operational-exceptions', OperationalExceptionsController::class);
Route::get('/business-audit', \App\Http\Controllers\Api\BusinessAuditController::class)->middleware('throttle:60,1');
Route::get('/subscription-capacity', \App\Http\Controllers\Api\HotelSubscriptionCapacityController::class)->middleware('throttle:30,1,pms-hotel-capacity');
Route::get('/staff', [HotelStaffController::class, 'index']);
Route::get('/staff/permissions', [HotelStaffController::class, 'permissions']);
Route::get('/staff/invitations', [StaffInvitationController::class, 'index']);
Route::post('/staff/invitations', [StaffInvitationController::class, 'store'])->middleware('throttle:10,1');
Route::patch('/staff/invitations/{invitation}/revoke', [StaffInvitationController::class, 'revoke'])->whereNumber('invitation');
Route::get('/staff/history', [HotelStaffController::class, 'history']);
Route::post('/staff/create-account', [HotelStaffController::class, 'createAccount'])->middleware('throttle:5,1');
Route::post('/staff', [HotelStaffController::class, 'attach']);
Route::patch('/staff/{userId}', [HotelStaffController::class, 'update'])->whereNumber('userId');

Route::get('/staff/roles', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'index']);
Route::post('/staff/roles', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'store']);
Route::patch('/staff/roles/{roleId}', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'update'])->whereNumber('roleId');
Route::patch('/staff/{userId}/custom-role', [\App\Http\Controllers\Api\HotelCustomRoleController::class, 'assign'])->whereNumber('userId');
