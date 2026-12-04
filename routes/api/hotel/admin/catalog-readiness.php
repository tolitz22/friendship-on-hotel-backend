<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CatalogEditController;
use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\HousekeepingTaskController;
use App\Http\Controllers\Api\MaintenanceWorkOrderController;
use App\Http\Controllers\Api\RoomCatalogController;
use App\Http\Controllers\Api\RoomReadinessController;
use App\Http\Controllers\Api\ReadinessEnforcementPolicyController;
use Illuminate\Support\Facades\Route;

Route::post('/room-types', [RoomCatalogController::class, 'createRoomType'])->middleware('hotel.permission:rooms.catalog_manage');
Route::post('/rooms', [RoomCatalogController::class, 'createRoom'])->middleware('hotel.permission:rooms.catalog_manage');
Route::patch('/room-types/{type}', [CatalogEditController::class, 'updateType'])->whereNumber('type')->middleware('hotel.permission:rooms.catalog_manage');
Route::patch('/rooms/{room}', [CatalogEditController::class, 'updateRoom'])->whereNumber('room')->middleware('hotel.permission:rooms.catalog_manage');
Route::get('/catalog-audit', [CatalogEditController::class, 'audit']);
Route::patch('/readiness/enforcement-policy', [ReadinessEnforcementPolicyController::class, 'update'])->middleware('hotel.permission:readiness.policy_manage');
Route::post('/rooms/{room}/readiness/inspections', [RoomReadinessController::class, 'inspect'])->whereNumber('room')->middleware('hotel.permission:readiness.inspect');
Route::post('/rooms/{room}/readiness/inspections/{inspection}/review', [RoomReadinessController::class, 'review'])->whereNumber('room')->whereNumber('inspection')->middleware('hotel.permission:readiness.review');
Route::post('/housekeeping-tasks', [HousekeepingTaskController::class, 'store']);
Route::post('/maintenance-work-orders', [MaintenanceWorkOrderController::class, 'store']);
Route::patch('/guests/{guest}', [GuestController::class, 'update'])->whereNumber('guest');
