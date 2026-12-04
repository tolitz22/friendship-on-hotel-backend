<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Read-only hotel-scoped reports. Explicit grants do not authorize financial writes.
Route::get('/occupancy-coverage-report', \App\Http\Controllers\Api\OccupancyCoverageReportController::class)->middleware('hotel.permission:reports.physical_occupancy');

Route::get('/reports/occupancy-rates', \App\Http\Controllers\Api\OccupancyRatesReportController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.occupancy_rates');

Route::get('/reports/arrivals-departures', \App\Http\Controllers\Api\ArrivalsDeparturesReportController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.arrivals_departures');

Route::get('/reports/room-type-performance', \App\Http\Controllers\Api\RoomTypePerformanceReportController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.room_type');

Route::get('/reports/booking-channel-analytics', \App\Http\Controllers\Api\BookingChannelAnalyticsController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.channels');

Route::get('/reports/website-conversion', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'report'])
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.website_conversion');

Route::get('/reports/complimentary-authorizations', \App\Http\Controllers\Api\ComplimentaryAuthorizationController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.complimentary');

Route::get('/reports/revenue-by-source', \App\Http\Controllers\Api\RevenueBySourceReportController::class)
    ->middleware('throttle:30,1')->middleware('hotel.permission:reports.revenue_source');

Route::get('/finance/tax-transactions', [\App\Http\Controllers\Api\TaxTransactionReportController::class, 'index'])->middleware('throttle:20,1')->middleware('hotel.permission:reports.tax');

Route::get('/finance/tax-transactions/{transaction}', [\App\Http\Controllers\Api\TaxTransactionReportController::class, 'show'])->whereNumber('transaction')->middleware('throttle:30,1')->middleware('hotel.permission:reports.tax');

Route::get('/finance/tax-summary', \App\Http\Controllers\Api\TaxSummaryReportController::class)->middleware('throttle:15,1')->middleware('hotel.permission:reports.tax');

// Explicitly delegated read-only register and audit endpoints. Staff administration and financial writes stay protected.
Route::get('/transactions', \App\Http\Controllers\Api\TransactionIndexController::class)->middleware(['hotel.permission:finance.read','hotel.permission:finance.transactions']);
Route::get('/reports/reservation-balances', \App\Http\Controllers\Api\ReservationBalancesReportController::class)
    ->middleware(['hotel.permission:finance.read', 'hotel.permission:finance.transactions', 'throttle:30,1']);
Route::get('/business-audit', \App\Http\Controllers\Api\BusinessAuditController::class)->middleware('throttle:60,1')->middleware('hotel.permission:settings.audit');
