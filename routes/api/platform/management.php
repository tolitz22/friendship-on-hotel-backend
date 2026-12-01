<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/platform/subscription-invoices/{invoice}/payments', [\App\Http\Controllers\Api\PlatformSubscriptionPaymentController::class, 'index'])->whereNumber('invoice')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-payment-list']);
Route::post('/platform/subscription-invoices/{invoice}/payments', [\App\Http\Controllers\Api\PlatformSubscriptionPaymentController::class, 'store'])->whereNumber('invoice')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-payment-record']);
Route::put('/platform/subscription-invoices/{invoice}/payments/{payment}/review', [\App\Http\Controllers\Api\PlatformSubscriptionPaymentController::class, 'review'])->whereNumber(['invoice', 'payment'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-payment-review']);
Route::get('/platform/subscription-invoices', [\App\Http\Controllers\Api\PlatformSubscriptionInvoiceController::class, 'index'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-invoices']);
Route::post('/platform/hotels/{hotel}/subscription-invoices', [\App\Http\Controllers\Api\PlatformSubscriptionInvoiceController::class, 'store'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-invoice-issue']);
Route::get('/platform/hotel-subscriptions', [\App\Http\Controllers\Api\PlatformHotelSubscriptionController::class, 'index'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-subscriptions']);
Route::put('/platform/hotel-subscriptions/{hotel}', [\App\Http\Controllers\Api\PlatformHotelSubscriptionController::class, 'update'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-subscription-update']);
Route::get('/platform/hotel-subscriptions/{hotel}/history', [\App\Http\Controllers\Api\PlatformHotelSubscriptionController::class, 'history'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-subscription-history']);
Route::get('/platform/subscription-plans', [\App\Http\Controllers\Api\PlatformSubscriptionPlanController::class, 'index'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-plans']);
Route::post('/platform/subscription-plans', [\App\Http\Controllers\Api\PlatformSubscriptionPlanController::class, 'store'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-plan-create']);
Route::put('/platform/subscription-plans/{plan}', [\App\Http\Controllers\Api\PlatformSubscriptionPlanController::class, 'update'])->whereNumber('plan')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:10,1,pms-platform-plan-update']);
Route::get('/platform/subscription-plans/{plan}/history', [\App\Http\Controllers\Api\PlatformSubscriptionPlanController::class, 'history'])->whereNumber('plan')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-plan-history']);
Route::get('/platform/hotels/{hotel}/access', [\App\Http\Controllers\Api\PlatformHotelAccessController::class, 'show'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-hotel-access']);
Route::put('/platform/hotels/{hotel}/access', [\App\Http\Controllers\Api\PlatformHotelAccessController::class, 'update'])->whereNumber('hotel')->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:5,1,pms-platform-hotel-access-update']);
Route::get('/platform/hotels', [\App\Http\Controllers\Api\PlatformHotelController::class, 'index'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:30,1,pms-platform-hotels']);
Route::post('/platform/hotels', [\App\Http\Controllers\Api\PlatformHotelController::class, 'store'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:5,1,pms-platform-hotel-create']);
Route::get('/platform/workers', \App\Http\Controllers\Api\PlatformWorkerHealthController::class)->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:6,1,pms-platform-workers']);
Route::get('/platform/health', \App\Http\Controllers\Api\PlatformHealthController::class)->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:6,1,pms-platform-health']);
Route::get('/platform/monitoring/metrics', [\App\Http\Controllers\Api\PlatformMonitoringController::class, 'metrics'])->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:20,1,pms-platform-metrics']);
Route::get('/platform/monitoring', \App\Http\Controllers\Api\PlatformMonitoringController::class)->middleware([\App\Http\Middleware\EnsurePlatformAdmin::class, 'throttle:20,1,pms-platform-monitoring']);
