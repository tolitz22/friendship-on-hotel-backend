<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/platform/hotels/{hotel}/impersonation-users', [\App\Http\Controllers\Api\PlatformImpersonationController::class, 'users'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1']);
Route::post('/platform/impersonation/start', [\App\Http\Controllers\Api\PlatformImpersonationController::class, 'start'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:5,1']);
Route::get('/platform/impersonation/history', [\App\Http\Controllers\Api\PlatformImpersonationController::class, 'history'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1']);
