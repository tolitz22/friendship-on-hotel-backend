<?php

declare(strict_types=1);

use App\Http\Controllers\Api\FolioSettlementController;
use App\Http\Controllers\Api\FolioRefundDisbursementController;
use App\Http\Controllers\Api\NightAuditPreviewController;
use App\Http\Controllers\Api\NightAuditReviewController;
use App\Http\Controllers\Api\FinancialBusinessDayController;
use App\Http\Controllers\Api\FinancialTaxPolicyController;
use App\Http\Controllers\Api\FolioNightAssessmentController;
use App\Http\Controllers\Api\FolioNightCorrectionController;
use Illuminate\Support\Facades\Route;

// Tax preview is explicitly nonposting; approval does not touch guest balances.
Route::get('/finance/verified-night-batches', [\App\Http\Controllers\Api\VerifiedNightBatchController::class, 'index'])->middleware('throttle:30,1');
Route::post('/finance/verified-night-batches', [\App\Http\Controllers\Api\VerifiedNightBatchController::class, 'store'])->middleware('throttle:5,1');
Route::get('/bookings/{booking}/folio-night-entries', [FolioNightAssessmentController::class, 'nights'])
    ->whereNumber('booking');
Route::get('/bookings/{booking}/folio-night-assessments', [FolioNightAssessmentController::class, 'index'])
    ->whereNumber('booking');
Route::post('/bookings/{booking}/folio-night-assessments', [FolioNightAssessmentController::class, 'prepare'])
    ->whereNumber('booking')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/folio-night-assessments/prepare-verified', [FolioNightAssessmentController::class, 'prepareVerified'])
    ->whereNumber('booking')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/folio-night-assessments/{assessment}/approve', [FolioNightAssessmentController::class, 'approve'])
    ->whereNumber('booking')->whereNumber('assessment')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/folio-night-assessments/{assessment}/recognize', [FolioNightAssessmentController::class, 'recognize'])
    ->whereNumber('booking')->whereNumber('assessment')->middleware('throttle:10,1');
Route::get('/bookings/{booking}/folio-night-assessments/{assessment}/corrections', [FolioNightCorrectionController::class, 'index'])
    ->whereNumber('booking')->whereNumber('assessment');
Route::post('/bookings/{booking}/folio-night-assessments/{assessment}/corrections', [FolioNightCorrectionController::class, 'prepare'])
    ->whereNumber('booking')->whereNumber('assessment')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/folio-night-assessments/{assessment}/corrections/{correction}/approve', [FolioNightCorrectionController::class, 'approve'])
    ->whereNumber('booking')->whereNumber('assessment')->whereNumber('correction')->middleware('throttle:5,1');
Route::post('/bookings/{booking}/payment-records/{payment}/verification', [FolioSettlementController::class, 'verifyPrepare'])
    ->whereNumber('booking')->whereNumber('payment')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/settlement-verifications/{verification}/review', [FolioSettlementController::class, 'verifyReview'])
    ->whereNumber('booking')->whereNumber('verification')->middleware('throttle:10,1');
Route::post('/bookings/{booking}/payment-records/{payment}/allocations', [FolioSettlementController::class, 'allocations'])
    ->whereNumber('booking')->whereNumber('payment')->middleware('throttle:20,1');
Route::get('/bookings/{booking}/refund-disbursements', [FolioRefundDisbursementController::class, 'index'])
    ->whereNumber('booking');
Route::post('/bookings/{booking}/refund-requests/{refund}/disbursement-evidence', [FolioRefundDisbursementController::class, 'record'])
    ->whereNumber('booking')->whereNumber('refund')->middleware('throttle:10,1,pms-post-bookings-id-refund-requests-id-disbursement-evidence')->middleware('hotel.permission:finance.refund_request');
Route::post('/bookings/{booking}/refund-disbursements/{evidence}/review', [FolioRefundDisbursementController::class, 'review'])
    ->whereNumber('booking')->whereNumber('evidence')->middleware('throttle:10,1,pms-post-bookings-id-refund-disbursements-id-review')->middleware('hotel.permission:finance.refund_review');
Route::post('/bookings/{booking}/settlement-signoff', [FolioSettlementController::class, 'signoff'])
    ->whereNumber('booking')->middleware('throttle:5,1');
Route::get('/finance/tax-transactions', [\App\Http\Controllers\Api\TaxTransactionReportController::class, 'index'])->middleware('throttle:20,1')->middleware('hotel.permission:reports.tax');
Route::get('/finance/tax-transactions/{transaction}', [\App\Http\Controllers\Api\TaxTransactionReportController::class, 'show'])->whereNumber('transaction')->middleware('throttle:30,1')->middleware('hotel.permission:reports.tax');
Route::get('/finance/tax-summary', \App\Http\Controllers\Api\TaxSummaryReportController::class)->middleware('throttle:15,1')->middleware('hotel.permission:reports.tax');
Route::get('/finance/tax-policies', [FinancialTaxPolicyController::class, 'index']);
Route::post('/finance/tax-policies', [FinancialTaxPolicyController::class, 'draft'])
    ->middleware('throttle:10,1');
Route::post('/finance/tax-policies/{policy}/approve', [FinancialTaxPolicyController::class, 'approve'])
    ->whereNumber('policy')->middleware('throttle:5,1');
Route::get('/finance/tax-preview', [FinancialTaxPolicyController::class, 'preview']);
Route::get('/finance/business-day', [FinancialBusinessDayController::class, 'show']);
Route::post('/finance/business-day/initialize', [FinancialBusinessDayController::class, 'initialize'])
    ->middleware('throttle:5,1,business-date-setup');
Route::post('/finance/business-day/close', [FinancialBusinessDayController::class, 'close'])
    ->middleware('throttle:5,1,pms-post-finance-business-day-close');
Route::get('/night-audit/preview', NightAuditPreviewController::class);
Route::get('/night-audit/review', [NightAuditReviewController::class,'show']);
Route::post('/night-audit/review', [NightAuditReviewController::class,'store'])->middleware('throttle:10,1');

Route::post('/bookings/{booking}/payment-records/{payment}/gateway-application', [\App\Http\Controllers\Api\GatewayDepositApplicationController::class, 'apply'])->whereNumber('booking')->whereNumber('payment')->middleware('throttle:10,1');
