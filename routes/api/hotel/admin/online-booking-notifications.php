<?php
declare(strict_types=1);
use App\Http\Controllers\Api\GuestConfirmationEmailController;
use Illuminate\Support\Facades\Route;
Route::get('/online-booking-notifications',[GuestConfirmationEmailController::class,'index'])->middleware('throttle:60,1')->middleware('hotel.permission:settings.notifications');
Route::put('/online-booking-notifications',[GuestConfirmationEmailController::class,'update'])->middleware('throttle:20,1')->middleware('hotel.permission:settings.notifications');
