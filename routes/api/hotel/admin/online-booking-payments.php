<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OnlineBookingPaymentController;
use App\Http\Controllers\Api\GatewayAccountingPreviewController;
use Illuminate\Support\Facades\Route;

Route::get('/online-booking-payments', [OnlineBookingPaymentController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-payments/{hold}/reconcile', [OnlineBookingPaymentController::class, 'reconcile'])->whereUuid('hold')->middleware('throttle:10,1');

Route::get('/online-booking-gateway-accounting', [GatewayAccountingPreviewController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-gateway-accounting/payouts', [GatewayAccountingPreviewController::class, 'store'])->middleware('throttle:15,1');
Route::post('/online-booking-gateway-accounting/payouts/{payout}/review', [GatewayAccountingPreviewController::class, 'review'])->whereUuid('payout')->middleware('throttle:15,1');

Route::get('/online-booking-live-payments', [\App\Http\Controllers\Api\LiveGatewayPaymentController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-live-payments/{hold}/reconcile', [\App\Http\Controllers\Api\LiveGatewayPaymentController::class, 'reconcile'])->whereUuid('hold')->middleware('throttle:10,1');

Route::get('/online-booking-live-payouts', [\App\Http\Controllers\Api\LiveGatewayPayoutController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-live-payouts', [\App\Http\Controllers\Api\LiveGatewayPayoutController::class, 'prepare'])->middleware('throttle:5,1');
Route::post('/online-booking-live-payouts/{payout}/review', [\App\Http\Controllers\Api\LiveGatewayPayoutController::class, 'review'])->whereUuid('payout')->middleware('throttle:5,1');

Route::get('/online-booking-live-exceptions', [\App\Http\Controllers\Api\LiveGatewayExceptionController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-live-exceptions/import', [\App\Http\Controllers\Api\LiveGatewayExceptionController::class, 'import'])->middleware('throttle:5,1');
Route::post('/online-booking-live-exceptions/{exception}/review', [\App\Http\Controllers\Api\LiveGatewayExceptionController::class, 'review'])->whereUuid('exception')->middleware('throttle:10,1');

Route::post('/online-booking-live-exceptions/{exception}/post-refund', [\App\Http\Controllers\Api\LiveGatewayRefundPostingController::class, 'post'])->whereUuid('exception')->middleware('throttle:5,1');

Route::post('/online-booking-live-exceptions/{exception}/post-booking-refund', [\App\Http\Controllers\Api\LiveBookingRefundController::class, 'post'])->whereUuid('exception')->middleware('throttle:5,1');
Route::post('/online-booking-live-exceptions/{exception}/cancel-refunded-booking', [\App\Http\Controllers\Api\LiveBookingRefundController::class, 'cancel'])->whereUuid('exception')->middleware('throttle:5,1');

Route::get('/online-booking-live-events', [\App\Http\Controllers\Api\LiveGatewayWebhookController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-live-events/{event}/retry', [\App\Http\Controllers\Api\LiveGatewayWebhookController::class, 'retry'])->whereUuid('event')->middleware('throttle:10,1');

Route::post('/online-booking-live-payouts/{payout}/return', [\App\Http\Controllers\Api\LiveGatewayPayoutReturnController::class, 'prepare'])->whereUuid('payout')->middleware('throttle:5,1');
Route::post('/online-booking-live-payouts/{payout}/return/review', [\App\Http\Controllers\Api\LiveGatewayPayoutReturnController::class, 'review'])->whereUuid('payout')->middleware('throttle:5,1');

Route::post('/online-booking-live-exceptions/{exception}/post-chargeback', [\App\Http\Controllers\Api\LiveGatewayChargebackController::class, 'post'])->whereUuid('exception')->middleware('throttle:5,1');

Route::post('/online-booking-live-exceptions/{exception}/recovery', [\App\Http\Controllers\Api\LiveDisputeRecoveryController::class, 'prepare'])->whereUuid('exception')->middleware('throttle:5,1');
Route::post('/online-booking-live-exceptions/{exception}/recovery/review', [\App\Http\Controllers\Api\LiveDisputeRecoveryController::class, 'review'])->whereUuid('exception')->middleware('throttle:5,1');

Route::post('/online-booking-live-refunds/{hold}/prepare', [\App\Http\Controllers\Api\LiveRefundRequestController::class, 'prepare'])->whereUuid('hold')->middleware('throttle:5,1');
Route::post('/online-booking-live-refunds/{hold}/submit', [\App\Http\Controllers\Api\LiveRefundRequestController::class, 'submit'])->whereUuid('hold')->middleware('throttle:5,1');
Route::post('/online-booking-live-refunds/{hold}/verify', [\App\Http\Controllers\Api\LiveRefundRequestController::class, 'verify'])->whereUuid('hold')->middleware('throttle:10,1');
Route::get('/online-booking-live-refunds', [\App\Http\Controllers\Api\LiveRefundRequestController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-live-exceptions/{exception}/recovery/disposition', [\App\Http\Controllers\Api\RecoveryDispositionController::class, 'prepare'])->whereUuid('exception')->middleware('throttle:5,1');
Route::post('/online-booking-live-exceptions/{exception}/recovery/disposition/review', [\App\Http\Controllers\Api\RecoveryDispositionController::class, 'review'])->whereUuid('exception')->middleware('throttle:5,1');
