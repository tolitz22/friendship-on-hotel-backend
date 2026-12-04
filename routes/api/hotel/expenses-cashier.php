<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CashierShiftController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\EmployeeReimbursementController;
use App\Http\Controllers\Api\SupplierBillController;
use App\Http\Controllers\Api\ExpenseCorrectionController;
use Illuminate\Support\Facades\Route;

Route::get('/employee-reimbursements', [EmployeeReimbursementController::class, 'index'])->middleware('hotel.permission:reimbursement.read_own');
Route::get('/employee-reimbursements/{claim}', [EmployeeReimbursementController::class, 'show'])->whereNumber('claim')->middleware('hotel.permission:reimbursement.read_own');
Route::post('/employee-reimbursements', [EmployeeReimbursementController::class, 'store'])->middleware('hotel.permission:reimbursement.submit')->middleware('throttle:20,1');
Route::post('/employee-reimbursements/{claim}/decision', [EmployeeReimbursementController::class, 'decide'])->whereNumber('claim')->middleware('hotel.permission:reimbursement.review')->middleware('throttle:20,1');
Route::post('/employee-reimbursements/{claim}/payments', [EmployeeReimbursementController::class, 'pay'])->whereNumber('claim')->middleware('hotel.permission:reimbursement.pay')->middleware('throttle:20,1');
Route::get('/supplier-bills', [SupplierBillController::class, 'index'])->middleware('hotel.permission:supplier.read');
Route::get('/supplier-bills/aging', [SupplierBillController::class, 'aging'])->middleware('hotel.permission:supplier.read');
Route::get('/supplier-bills/{bill}', [SupplierBillController::class, 'show'])->whereNumber('bill')->middleware('hotel.permission:supplier.read');
Route::post('/supplier-bills', [SupplierBillController::class, 'store'])->middleware('hotel.permission:supplier.bill.post')->middleware('throttle:20,1');
Route::post('/supplier-bills/{bill}/payments', [SupplierBillController::class, 'pay'])->whereNumber('bill')->middleware('hotel.permission:supplier.bill.pay')->middleware('throttle:20,1');
Route::get('/suppliers', [SupplierController::class, 'index'])->middleware('hotel.permission:supplier.read');
Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->whereNumber('supplier')->middleware('hotel.permission:supplier.read');
Route::post('/suppliers', [SupplierController::class, 'store'])->middleware('hotel.permission:supplier.manage')->middleware('throttle:20,1');
Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->whereNumber('supplier')->middleware('hotel.permission:supplier.manage')->middleware('throttle:20,1');
Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('hotel.permission:expense.read');
Route::post('/expenses', [ExpenseController::class, 'recordDirect'])->middleware('hotel.permission:expense.record_direct')->middleware('throttle:20,1');
Route::get('/expenses/exceptions', [ExpenseController::class, 'exceptions'])->middleware('hotel.permission:expense.read');
Route::get('/expenses/policy', [ExpenseController::class, 'policy'])->middleware('hotel.permission:expense.read');
Route::put('/expenses/policy', [ExpenseController::class, 'updatePolicy'])->middleware('hotel.permission:expense.policy')->middleware('throttle:10,1');
Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])->whereNumber('expense')->middleware('hotel.permission:expense.read');
Route::get('/expenses/{expense}/history', [ExpenseCorrectionController::class, 'history'])->whereNumber('expense')->middleware('hotel.permission:expense.read');
Route::post('/expenses/{expense}/corrections', [ExpenseCorrectionController::class, 'requestCorrection'])->whereNumber('expense')->middleware('hotel.permission:expense.review')->middleware('throttle:20,1');
Route::post('/expense-corrections/{correction}/decision', [ExpenseCorrectionController::class, 'decide'])->whereNumber('correction')->middleware('hotel.permission:expense.review')->middleware('throttle:20,1');
Route::get('/cashier-shifts/{shift}/expenses/{expense}/cash-return-quote', [ExpenseCorrectionController::class, 'returnQuote'])->whereNumber('shift')->whereNumber('expense')->middleware('hotel.permission:expense.cash_return')->middleware('hotel.permission:expense.record')->middleware('throttle:30,1')->middleware('cashier.enabled');
Route::post('/cashier-shifts/{shift}/expenses/{expense}/cash-returns', [ExpenseCorrectionController::class, 'recordReturn'])->whereNumber('shift')->whereNumber('expense')->middleware('hotel.permission:expense.cash_return')->middleware('hotel.permission:expense.record')->middleware('throttle:20,1')->middleware('cashier.enabled');
Route::post('/expense-cash-returns/{cashReturn}/review', [ExpenseCorrectionController::class, 'reviewReturn'])->whereNumber('cashReturn')->middleware('hotel.permission:expense.review')->middleware('throttle:20,1')->middleware('cashier.enabled');
Route::post('/expenses/{expense}/review', [ExpenseController::class, 'review'])->whereNumber('expense')->middleware('hotel.permission:expense.review')->middleware('throttle:20,1');
Route::post('/cashier-shifts/{shift}/expense-payouts', [ExpenseController::class, 'record'])->whereNumber('shift')->middleware('hotel.permission:cashier.write')->middleware('hotel.permission:expense.record')->middleware('throttle:20,1')->middleware('cashier.enabled');
Route::get('/cashier-shifts', [CashierShiftController::class, 'index'])->middleware('hotel.permission:cashier.read');
Route::get('/cashier-shifts/current', [CashierShiftController::class, 'current'])->middleware('hotel.permission:cashier.read');
Route::get('/cashier-shifts/{shift}', [CashierShiftController::class, 'show'])->whereNumber('shift')->middleware('hotel.permission:cashier.read');
Route::get('/cashier-shifts/{shift}/history', [CashierShiftController::class, 'history'])->whereNumber('shift')->middleware('hotel.permission:cashier.read');
Route::post('/cashier-shifts', [CashierShiftController::class, 'open'])->middleware('hotel.permission:cashier.open')->middleware('throttle:20,1')->middleware('cashier.enabled');
Route::post('/cashier-shifts/{shift}/bookings/{booking}/cash-receipts', [CashierShiftController::class, 'receive'])
    ->whereNumber('shift')->whereNumber('booking')->middleware('hotel.permission:finance.collect')->middleware('throttle:30,1')->middleware('cashier.enabled');
Route::post('/cashier-shifts/{shift}/recount', [CashierShiftController::class, 'recount'])
    ->whereNumber('shift')->middleware('hotel.permission:cashier.recount')->middleware('throttle:20,1')->middleware('cashier.enabled');
Route::post('/cashier-shifts/{shift}/close', [CashierShiftController::class, 'close'])
    ->whereNumber('shift')->middleware('hotel.permission:cashier.close')->middleware('throttle:20,1')->middleware('cashier.enabled');

Route::post('/group-reservations/{group}/payment-receipts', \App\Http\Controllers\Api\GroupPaymentController::class)
    ->whereNumber('group')->middleware('hotel.permission:finance.collect')->middleware('throttle:20,1');
