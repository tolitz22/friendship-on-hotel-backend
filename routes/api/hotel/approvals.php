<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ManagerApprovalController;
use Illuminate\Support\Facades\Route;

// Reception can request narrow exceptions; managers can review and
// atomically execute them through the original domain services.
Route::get('/approval-requests', [ManagerApprovalController::class, 'index'])
    ->middleware('hotel.permission:approval.read');
Route::get('/approval-requests/{approval}/history', [ManagerApprovalController::class, 'history'])
    ->whereNumber('approval')->middleware('hotel.permission:approval.read');
Route::post('/bookings/{booking}/approval-requests', [ManagerApprovalController::class, 'store'])
    ->whereNumber('booking')->middleware('hotel.permission:approval.request')
    ->middleware('throttle:20,1');
