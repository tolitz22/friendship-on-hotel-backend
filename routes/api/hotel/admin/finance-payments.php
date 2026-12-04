<?php

declare(strict_types=1);

use App\Http\Controllers\Api\FolioAccountingController;
use App\Http\Controllers\Api\FinancePolicyController;
use App\Http\Controllers\Api\PayMongoSandboxController;
use App\Http\Controllers\Api\FinanceEventReviewController;
use Illuminate\Support\Facades\Route;

Route::post('/finance/charge-policy-drafts', [FinancePolicyController::class, 'draft']);
Route::post('/finance/charge-policy-drafts/{policy}/review', [FinancePolicyController::class, 'reviewDraft'])->whereNumber('policy');
Route::get('/finance/events', [FinanceEventReviewController::class, 'inbox']);
Route::get('/finance/paymongo-sandbox/events', [PayMongoSandboxController::class, 'index']);
Route::post('/bookings/{booking}/finance-event-reviews', [FinanceEventReviewController::class, 'match'])->whereNumber('booking');
Route::post('/bookings/{booking}/refund-requests', [FinancePolicyController::class, 'requestRefund'])->whereNumber('booking')->middleware('hotel.permission:finance.refund_request');
Route::post('/bookings/{booking}/refund-requests/{refund}/review', [FinancePolicyController::class, 'reviewRefund'])->whereNumber('booking')->whereNumber('refund')->middleware('hotel.permission:finance.refund_review');
Route::post('/bookings/{booking}/cancel-priced-unpaid', [FolioAccountingController::class, 'cancelUnpaid'])->whereNumber('booking');
Route::post('/bookings/{booking}/folio-adjustments', [FolioAccountingController::class, 'adjust'])->whereNumber('booking')->middleware('hotel.permission:finance.adjust');
Route::post('/bookings/{booking}/payment-records', [FolioAccountingController::class, 'recordPayment'])->whereNumber('booking')->middleware('hotel.permission:finance.collect');
Route::post('/bookings/{booking}/payment-records/{payment}/review', [FolioAccountingController::class, 'reviewPayment'])->whereNumber('booking')->whereNumber('payment');
Route::post('/bookings/{booking}/payment-records/{payment}/void', [FolioAccountingController::class, 'voidPayment'])
    ->whereNumber('booking')->whereNumber('payment')->middleware('throttle:10,1')->middleware('hotel.permission:finance.void');

Route::get('/transactions', \App\Http\Controllers\Api\TransactionIndexController::class)->middleware('hotel.permission:finance.transactions');

Route::get('/reports/reservation-balances', \App\Http\Controllers\Api\ReservationBalancesReportController::class)
    ->middleware(['hotel.permission:finance.read', 'hotel.permission:finance.transactions', 'throttle:30,1']);

Route::get('/reports/cancellations', \App\Http\Controllers\Api\CancellationsReportController::class)
    ->middleware('throttle:20,1');

Route::get('/reports/extra-sales', \App\Http\Controllers\Api\ExtraSalesReportController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/guest-statistics', \App\Http\Controllers\Api\GuestStatisticsReportController::class)
    ->middleware('throttle:30,1');
