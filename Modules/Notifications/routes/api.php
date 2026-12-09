<?php

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\NotificationController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1/me')->group(function () {
    Route::get('notification-settings', [NotificationController::class, 'settings']);
    Route::put('notification-settings', [NotificationController::class, 'updateSettings']);
    Route::post('notification-settings/test', [NotificationController::class, 'test']);
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read', [NotificationController::class, 'readAll']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id');
});
