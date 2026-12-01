<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HousekeepingTaskController;
use App\Http\Controllers\Api\HousekeepingHandoffController;
use App\Http\Controllers\Api\MaintenanceWorkOrderController;
use Illuminate\Support\Facades\Route;

Route::patch('/housekeeping-tasks/{task}', [HousekeepingTaskController::class, 'update'])->whereNumber('task');
Route::post('/housekeeping-tasks/{task}/claim', [HousekeepingTaskController::class, 'claim'])->whereNumber('task')->middleware('throttle:20,1');
Route::post('/housekeeping-tasks/{task}/final-inspection', [HousekeepingTaskController::class, 'inspect'])->whereNumber('task')->middleware('throttle:20,1');
Route::patch('/maintenance-work-orders/{order}', [MaintenanceWorkOrderController::class, 'update'])->whereNumber('order');
Route::get('/housekeeping/handoff', HousekeepingHandoffController::class)
    ->middleware('hotel.admin');
Route::get('/housekeeping/my-assignments', [HousekeepingHandoffController::class, 'myAssignments']);
Route::get('/housekeeping/dashboard', [HousekeepingTaskController::class, 'dashboard']);
Route::get('/housekeeping/notifications', \App\Http\Controllers\Api\HousekeepingNotificationController::class)->middleware('throttle:30,1');
Route::get('/housekeeping/room-board', \App\Http\Controllers\Api\HousekeepingRoomBoardController::class)->middleware('throttle:30,1');
Route::get('/housekeeping/workload', [HousekeepingTaskController::class, 'workload'])->middleware('hotel.admin');
Route::get('/housekeeping/manager-report', [HousekeepingTaskController::class, 'managerReport'])->middleware('hotel.admin')->middleware('throttle:30,1');
Route::post('/housekeeping-tasks/{task}/maintenance-report', [MaintenanceWorkOrderController::class, 'reportFromHousekeeping'])->whereNumber('task')->middleware('throttle:20,1');
Route::get('/lost-found', [\App\Http\Controllers\Api\LostFoundController::class, 'index']);
Route::post('/lost-found', [\App\Http\Controllers\Api\LostFoundController::class, 'store'])->middleware('throttle:20,1');
Route::get('/lost-found/{item}/history', [\App\Http\Controllers\Api\LostFoundController::class, 'history'])->whereNumber('item');
Route::patch('/lost-found/{item}', [\App\Http\Controllers\Api\LostFoundController::class, 'update'])->whereNumber('item')->middleware(['hotel.admin', 'throttle:20,1']);
Route::get('/housekeeping-tasks', [HousekeepingTaskController::class, 'index']);
Route::get('/housekeeping-tasks/{task}', [HousekeepingTaskController::class, 'show'])->whereNumber('task');
Route::get('/housekeeping-tasks/{task}/history', [HousekeepingTaskController::class, 'history'])->whereNumber('task');
Route::get('/maintenance-work-orders', [MaintenanceWorkOrderController::class, 'index']);
Route::get('/maintenance-work-orders/{order}', [MaintenanceWorkOrderController::class, 'show'])->whereNumber('order');
Route::get('/maintenance-work-orders/{order}/history', [MaintenanceWorkOrderController::class, 'history'])->whereNumber('order');
