<?php
declare(strict_types=1);

use App\Http\Controllers\Api\HotelController;
use App\Http\Controllers\Api\RoomCatalogController;
use App\Http\Controllers\Api\CatalogEditController;
use App\Http\Controllers\Api\PublicHotelProfileController;
use App\Http\Controllers\Api\PublicRoomTypeController;
use Illuminate\Support\Facades\Route;

Route::patch('/', [HotelController::class, 'update'])->middleware('hotel.permission:settings.general_edit');

Route::put('/logo', [HotelController::class, 'updateLogo'])->middleware('throttle:10,1')->middleware('hotel.permission:settings.branding');

Route::post('/room-types', [RoomCatalogController::class, 'createRoomType'])->middleware('hotel.permission:rooms.catalog_manage');

Route::post('/rooms', [RoomCatalogController::class, 'createRoom'])->middleware('hotel.permission:rooms.catalog_manage');

Route::patch('/room-types/{type}', [CatalogEditController::class, 'updateType'])->whereNumber('type')->middleware('hotel.permission:rooms.catalog_manage');

Route::patch('/rooms/{room}', [CatalogEditController::class, 'updateRoom'])->whereNumber('room')->middleware('hotel.permission:rooms.catalog_manage');

Route::get('/public-profile', [PublicHotelProfileController::class, 'show'])->middleware('throttle:60,1')->middleware('hotel.permission:settings.website_profile');
Route::put('/public-profile', [PublicHotelProfileController::class, 'update'])->middleware('throttle:20,1')->middleware('hotel.permission:settings.website_profile');

Route::prefix('room-types/{type}/website')->where(['type' => '[0-9]+'])->middleware('hotel.permission:settings.website_rooms')->group(function (): void {
    Route::get('/', [PublicRoomTypeController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/', [PublicRoomTypeController::class, 'update'])->middleware('throttle:30,1');
    Route::post('/photos', [PublicRoomTypeController::class, 'upload'])->middleware('throttle:15,1');
    Route::get('/photos/{photo}', [PublicRoomTypeController::class, 'photo'])->whereNumber('photo')->middleware('throttle:120,1');
    Route::delete('/photos/{photo}', [PublicRoomTypeController::class, 'remove'])->whereNumber('photo')->middleware('throttle:20,1');
});

