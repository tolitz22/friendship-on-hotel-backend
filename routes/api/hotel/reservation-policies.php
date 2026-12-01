<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationScenarioController;
use App\Http\Controllers\Api\ReservationPolicyDraftController;
use App\Http\Controllers\Api\ReservationPolicyReadinessController;
use Illuminate\Support\Facades\Route;

Route::get('/reservation-simulation', ReservationScenarioController::class);
Route::get('/reservation-policy-draft', [ReservationPolicyDraftController::class, 'show']);
Route::get('/reservation-policy-readiness', ReservationPolicyReadinessController::class);
