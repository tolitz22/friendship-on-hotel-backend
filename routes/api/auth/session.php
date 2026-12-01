<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/impersonation/stop', [\App\Http\Controllers\Api\PlatformImpersonationController::class, 'stop'])->middleware('throttle:10,1');
Route::post('/telemetry/frontend-errors', \App\Http\Controllers\Api\FrontendErrorController::class)->middleware('throttle:12,1,pms-frontend-errors');
Route::get('/auth/me', [AuthController::class, 'me']);
Route::get('/auth/me/avatar', [\App\Http\Controllers\Api\UserAvatarController::class, 'show'])->middleware('throttle:60,1,pms-avatar-read');
Route::put('/auth/me/avatar', [\App\Http\Controllers\Api\UserAvatarController::class, 'update'])->middleware('throttle:10,1,pms-avatar-write');
