<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OccupancyVerificationController;
use App\Http\Controllers\Api\OccupancyInvestigationController;
use App\Http\Controllers\Api\OccupancyCoverageReportController;
use App\Http\Controllers\Api\KeycardAuthorizationController;
use Illuminate\Support\Facades\Route;

Route::get('/occupancy-coverage-report', OccupancyCoverageReportController::class);
Route::post('/keycard-authorizations/{authorization}/review', [KeycardAuthorizationController::class, 'review'])
    ->whereNumber('authorization')->middleware('throttle:20,1');
Route::post('/keycard-authorizations/{authorization}/revoke', [KeycardAuthorizationController::class, 'revoke'])
    ->whereNumber('authorization')->middleware('throttle:20,1');
Route::get('/occupancy-verifications/{verification}/investigation', [OccupancyInvestigationController::class, 'show'])
    ->whereNumber('verification');
Route::post('/occupancy-verifications/{verification}/investigation', [OccupancyInvestigationController::class, 'store'])
    ->whereNumber('verification')->middleware('throttle:10,1');
Route::post('/occupancy-verifications/{verification}/investigation/action', [OccupancyInvestigationController::class, 'update'])
    ->whereNumber('verification')->middleware('throttle:20,1');
Route::post('/occupancy-verifications', [OccupancyVerificationController::class, 'assign'])
    ->middleware('throttle:30,1');
Route::post('/occupancy-verifications/{verification}/review', [OccupancyVerificationController::class, 'review'])
    ->whereNumber('verification')->middleware('throttle:20,1');

Route::get('/reports/occupancy-rates', \App\Http\Controllers\Api\OccupancyRatesReportController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/arrivals-departures', \App\Http\Controllers\Api\ArrivalsDeparturesReportController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/room-type-performance', \App\Http\Controllers\Api\RoomTypePerformanceReportController::class)
    ->middleware('throttle:30,1');
