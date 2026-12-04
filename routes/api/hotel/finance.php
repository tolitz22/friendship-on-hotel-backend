<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationFinanceController;
use App\Http\Controllers\Api\FolioAccountingController;
use App\Http\Controllers\Api\FolioSettlementController;
use App\Http\Controllers\Api\FinanceFolioIndexController;
use App\Http\Controllers\Api\FinancePolicyController;
use App\Http\Controllers\Api\FinanceEventReviewController;
use App\Http\Controllers\Api\NightAuditFinancialReportController;
use App\Http\Controllers\Api\GuestIncidentalChargeController;
use Illuminate\Support\Facades\Route;

Route::get('/bookings/{booking}/folio', [ReservationFinanceController::class, 'folio'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/bookings/{booking}/tax-snapshot', [ReservationFinanceController::class, 'taxSnapshot'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/bookings/{booking}/folio-ledger', [FolioAccountingController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::post('/bookings/{booking}/incidental-charges', GuestIncidentalChargeController::class)
    ->whereNumber('booking')->middleware('hotel.permission:finance.incidental')
    ->middleware('throttle:20,1');
Route::get('/bookings/{booking}/payment-safety', [FolioAccountingController::class, 'paymentSafety'])
    ->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/finance/folios', FinanceFolioIndexController::class)->middleware('hotel.permission:finance.read');
Route::get('/finance/night-audit-reconciliation', NightAuditFinancialReportController::class)
    ->middleware('hotel.permission:reports.reconciliation');
Route::get('/bookings/{booking}/settlement-statement', [FolioSettlementController::class, 'statement'])
    ->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/finance/charge-policy-drafts', [FinancePolicyController::class, 'policies']);
Route::get('/bookings/{booking}/finance-event-reviews', [FinanceEventReviewController::class, 'index'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/bookings/{booking}/charge-preview', [FinancePolicyController::class, 'preview'])->whereNumber('booking')->middleware('hotel.permission:finance.read');
Route::get('/bookings/{booking}/refund-requests', [FinancePolicyController::class, 'refunds'])->whereNumber('booking')->middleware('hotel.permission:finance.read');

Route::get('/bookings/{booking}/consolidated-bill', \App\Http\Controllers\Api\ConsolidatedBookingBillController::class)
    ->whereNumber('booking')->middleware('hotel.permission:finance.read')->middleware('throttle:30,1');

Route::post('/bookings/{booking}/consolidated-payment-preview', \App\Http\Controllers\Api\ConsolidatedPaymentPreviewController::class)
    ->whereNumber('booking')->middleware(['hotel.permission:finance.read', 'hotel.permission:finance.collect', 'throttle:30,1']);
Route::post('/bookings/{booking}/consolidated-payments', \App\Http\Controllers\Api\ConsolidatedPaymentController::class)
    ->whereNumber('booking')->middleware(['hotel.permission:finance.read', 'hotel.permission:finance.collect', 'throttle:20,1']);
