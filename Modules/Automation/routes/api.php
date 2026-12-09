<?php

use Illuminate\Support\Facades\Route;
use Modules\Automation\Http\Controllers\AutomationController;
use Modules\Automation\Http\Controllers\ConfigBackupController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('devices/{device}/automation', [AutomationController::class, 'show']);
    Route::put('devices/{device}/automation', [AutomationController::class, 'saveTarget']);
    Route::delete('devices/{device}/automation', [AutomationController::class, 'deleteTarget']);
    Route::post('devices/{device}/automation/preview', [AutomationController::class, 'preview']);
    Route::post('devices/{device}/automation/changes', [AutomationController::class, 'storeChange']);
    Route::post('devices/{device}/automation/execute', [AutomationController::class, 'execute']);
    Route::delete('automation-changes/{change}', [AutomationController::class, 'cancelChange']);
    Route::get('customers/{customer}/automation/changes', [AutomationController::class, 'customerChanges']);

    // Konfigurationssicherung (#53)
    Route::get('devices/{device}/configs', [ConfigBackupController::class, 'index']);
    Route::post('devices/{device}/configs/fetch', [ConfigBackupController::class, 'fetch']);
    Route::get('device-configs/{config}', [ConfigBackupController::class, 'show']);
    Route::get('device-configs/{config}/diff', [ConfigBackupController::class, 'diff']);
});
