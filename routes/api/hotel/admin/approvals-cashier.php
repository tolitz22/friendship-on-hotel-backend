<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ManagerApprovalController;
use App\Http\Controllers\Api\CashierShiftController;
use Illuminate\Support\Facades\Route;

Route::post('/cashier-shifts/{shift}/approve-variance', [CashierShiftController::class, 'approveVariance'])
    ->whereNumber('shift')->middleware('throttle:20,1')->middleware('cashier.enabled')->middleware('hotel.permission:cashier.reconcile');
Route::post('/cashier-shifts/{shift}/approve-recount', [CashierShiftController::class, 'approveRecount'])
    ->whereNumber('shift')->middleware('throttle:20,1')->middleware('cashier.enabled')->middleware('hotel.permission:cashier.reconcile');
Route::post('/cashier-shifts/{shift}/reconcile', [CashierShiftController::class, 'reconcile'])
    ->whereNumber('shift')->middleware('throttle:20,1')->middleware('cashier.enabled')->middleware('hotel.permission:cashier.reconcile');
Route::post('/approval-requests/{approval}/review', [ManagerApprovalController::class, 'review'])
    ->whereNumber('approval')->middleware('throttle:20,1');
