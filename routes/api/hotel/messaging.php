<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::prefix('staff-messaging')->group(function (): void {
    Route::post('/realtime/auth', [\App\Http\Controllers\Api\StaffMessageController::class, 'realtimeAuth'])->middleware('throttle:30,1,pms-post-realtime-auth');
    Route::post('/conversations/{conversation}/announcements/{message}/acknowledge', [\App\Http\Controllers\Api\StaffMessageController::class, 'acknowledge'])->whereNumber('conversation')->whereNumber('message')->middleware('throttle:60,1,pms-post-conversations-id-announcements-id-acknowledge');
    Route::get('/records', [\App\Http\Controllers\Api\StaffMessageController::class, 'records'])->middleware('throttle:60,1,pms-get-records');
    Route::get('/directory', [\App\Http\Controllers\Api\StaffMessageController::class, 'directory'])->middleware('throttle:120,1,pms-get-directory');
    Route::get('/conversations', [\App\Http\Controllers\Api\StaffMessageController::class, 'index'])->middleware('throttle:120,1,pms-get-conversations');
    Route::post('/conversations', [\App\Http\Controllers\Api\StaffMessageController::class, 'create'])->middleware('throttle:20,1,pms-post-conversations');
    Route::get('/conversations/{conversation}', [\App\Http\Controllers\Api\StaffMessageController::class, 'show'])->whereNumber('conversation')->middleware('throttle:120,1,pms-get-conversations-id');
    Route::post('/conversations/{conversation}/messages', [\App\Http\Controllers\Api\StaffMessageController::class, 'send'])->whereNumber('conversation')->middleware('throttle:60,1,pms-post-conversations-id-messages');
    Route::get('/conversations/{conversation}/attachments/{attachment}', [\App\Http\Controllers\Api\StaffMessageController::class, 'download'])->whereNumber('conversation')->whereNumber('attachment')->middleware('throttle:60,1,pms-get-conversations-id-attachments-id');
    Route::post('/conversations/{conversation}/read', [\App\Http\Controllers\Api\StaffMessageController::class, 'read'])->whereNumber('conversation')->middleware('throttle:120,1,pms-post-conversations-id-read');
});
