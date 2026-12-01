<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\FinanceWebhookController;
use App\Http\Controllers\Api\PayMongoSandboxController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);
Route::post('/integrations/finance/custom-hmac-v1/events', FinanceWebhookController::class)->middleware('throttle:30,1');
Route::post('/integrations/paymongo/sandbox/events', [PayMongoSandboxController::class, 'webhook'])->middleware('throttle:30,1');

Route::post('/integrations/paymongo/live/{hotelId}/events', [\App\Http\Controllers\Api\LiveGatewayWebhookController::class, 'receive'])->whereNumber('hotelId')->middleware('throttle:120,1,paymongo-live');
