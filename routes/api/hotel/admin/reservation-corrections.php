<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationBookingController;
use App\Http\Controllers\Api\FrontDeskReservationController;
use App\Http\Controllers\Api\ReservationPolicyDraftController;
use Illuminate\Support\Facades\Route;

Route::post('/bookings/{booking}/dates/preview', [FrontDeskReservationController::class, 'previewAmendment'])->whereNumber('booking')->middleware('throttle:30,1');
Route::patch('/bookings/{booking}/dates', [FrontDeskReservationController::class, 'amend'])->whereNumber('booking');
Route::get('/bookings/{booking}/no-show-corrections', [\App\Http\Controllers\Api\NoShowCorrectionController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1,pms-get-bookings-id-no-show-corrections');
Route::post('/bookings/{booking}/no-show-corrections/{kind}', [\App\Http\Controllers\Api\NoShowCorrectionController::class, 'propose'])->whereNumber('booking')->whereIn('kind', ['room', 'fee'])->middleware('hotel.permission:finance.read')->middleware('throttle:10,1,pms-post-bookings-id-no-show-corrections-id');
Route::post('/bookings/{booking}/no-show-corrections/{kind}/{proposal}/{action}', [\App\Http\Controllers\Api\NoShowCorrectionController::class, 'decide'])->whereNumber('booking')->whereNumber('proposal')->whereIn('kind', ['room', 'fee'])->whereIn('action', ['approve', 'post'])->middleware('hotel.permission:finance.read')->middleware('throttle:5,1,pms-post-bookings-id-no-show-corrections-id-id-id');
Route::get('/bookings/{booking}/no-show-refunds', \App\Http\Controllers\Api\NoShowRefundOverviewController::class)->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1,pms-get-bookings-id-no-show-refunds');
Route::get('/bookings/{booking}/no-show-allocations', [\App\Http\Controllers\Api\NoShowAllocationController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1,pms-get-bookings-id-no-show-allocations');
Route::post('/bookings/{booking}/no-show-allocations/{payment}', [\App\Http\Controllers\Api\NoShowAllocationController::class, 'allocate'])->whereNumber('booking')->whereNumber('payment')->middleware('hotel.permission:finance.read')->middleware('throttle:10,1,pms-post-bookings-id-no-show-allocations-id');
Route::get('/bookings/{booking}/no-show-deposits', [\App\Http\Controllers\Api\NoShowDepositController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1,pms-get-bookings-id-no-show-deposits');
Route::post('/bookings/{booking}/no-show-deposits/{payment}/recognize', [\App\Http\Controllers\Api\NoShowDepositController::class, 'recognize'])->whereNumber('booking')->whereNumber('payment')->middleware('hotel.permission:finance.read')->middleware('throttle:10,1,pms-post-bookings-id-no-show-deposits-id-recognize');
Route::get('/bookings/{booking}/no-show-ledger-reconciliation', [\App\Http\Controllers\Api\NoShowFinancialReviewController::class, 'ledgerReconciliation'])->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1,pms-get-bookings-id-no-show-ledger-reconciliation');
Route::get('/bookings/{booking}/no-show-financial-review', [\App\Http\Controllers\Api\NoShowFinancialReviewController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::post('/bookings/{booking}/no-show-financial-review', [\App\Http\Controllers\Api\NoShowFinancialReviewController::class, 'apply'])
    ->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:10,1,pms-post-bookings-id-no-show-financial-review');
Route::post('/bookings/{booking}/no-show-financial-review/{review}/approve', [\App\Http\Controllers\Api\NoShowFinancialReviewController::class, 'approve'])
    ->whereNumber('booking')->whereNumber('review')->middleware('hotel.permission:finance.read')->middleware('throttle:10,1,pms-post-bookings-id-no-show-financial-review-id-approve');
Route::post('/bookings/{booking}/cancel', [ReservationBookingController::class, 'cancel'])->whereNumber('booking');
Route::patch('/reservation-policy-draft', [ReservationPolicyDraftController::class, 'update']);
Route::get('/reservation-policy-draft/history', [ReservationPolicyDraftController::class, 'history']);
