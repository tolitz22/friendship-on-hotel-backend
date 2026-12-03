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
Route::post('/bookings/{booking}/refund-requests', [FinancePolicyController::class, 'requestRefund'])->whereNumber('booking');
Route::post('/bookings/{booking}/refund-requests/{refund}/review', [FinancePolicyController::class, 'reviewRefund'])->whereNumber('booking')->whereNumber('refund');
Route::post('/bookings/{booking}/cancel-priced-unpaid', [FolioAccountingController::class, 'cancelUnpaid'])->whereNumber('booking');
Route::post('/bookings/{booking}/folio-adjustments', [FolioAccountingController::class, 'adjust'])->whereNumber('booking');
Route::post('/bookings/{booking}/payment-records', [FolioAccountingController::class, 'recordPayment'])->whereNumber('booking');
Route::post('/bookings/{booking}/payment-records/{payment}/review', [FolioAccountingController::class, 'reviewPayment'])->whereNumber('booking')->whereNumber('payment');
Route::post('/bookings/{booking}/payment-records/{payment}/void', [FolioAccountingController::class, 'voidPayment'])
    ->whereNumber('booking')->whereNumber('payment')->middleware('throttle:10,1');

Route::get('/transactions', \App\Http\Controllers\Api\TransactionIndexController::class);
