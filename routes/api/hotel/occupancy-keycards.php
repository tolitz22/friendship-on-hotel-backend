<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OccupancyVerificationController;
use App\Http\Controllers\Api\KeycardAuthorizationController;
use Illuminate\Support\Facades\Route;

// Independent observation: assigned housekeeping cannot edit bookings;
// front desk cannot submit or inspect occupancy verification evidence.
Route::get('/occupancy-verifications', [OccupancyVerificationController::class, 'index'])
    ->middleware('hotel.permission:occupancy.read');
Route::get('/occupancy-verifications/{verification}', [OccupancyVerificationController::class, 'show'])
    ->whereNumber('verification')->middleware('hotel.permission:occupancy.read');
Route::get('/occupancy-verifications/{verification}/history', [OccupancyVerificationController::class, 'history'])
    ->whereNumber('verification')->middleware('hotel.permission:occupancy.read');
Route::post('/occupancy-verifications/{verification}/observe', [OccupancyVerificationController::class, 'observe'])
    ->whereNumber('verification')->middleware('hotel.permission:occupancy.observe')
    ->middleware('throttle:20,1');

Route::get('/keycard-authorizations', [KeycardAuthorizationController::class, 'index'])
    ->middleware('hotel.permission:keycard.read');
Route::get('/keycard-authorizations/{authorization}/history', [KeycardAuthorizationController::class, 'history'])
    ->whereNumber('authorization')->middleware('hotel.permission:keycard.read');
Route::post('/keycard-authorizations', [KeycardAuthorizationController::class, 'store'])
    ->middleware('hotel.permission:keycard.request')->middleware('throttle:20,1');
