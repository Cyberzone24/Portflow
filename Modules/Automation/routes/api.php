<?php

use Illuminate\Support\Facades\Route;
use Modules\Automation\Http\Controllers\AutomationBatchController;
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

    // Rollouts über mehrere Geräte (#21)
    Route::get('customers/{customer}/automation/devices', [AutomationBatchController::class, 'devices']);
    Route::get('customers/{customer}/automation/batches', [AutomationBatchController::class, 'index']);
    Route::post('customers/{customer}/automation/batches/preview', [AutomationBatchController::class, 'preview']);
    Route::post('customers/{customer}/automation/batches', [AutomationBatchController::class, 'store']);
    Route::get('automation-batches/{batch}', [AutomationBatchController::class, 'show']);
    Route::post('automation-batches/{batch}/start', [AutomationBatchController::class, 'start']);
    Route::post('automation-batches/{batch}/cancel', [AutomationBatchController::class, 'cancel']);

    // Konfigurationssicherung (#53)
    Route::get('devices/{device}/configs', [ConfigBackupController::class, 'index']);
    Route::post('devices/{device}/configs/fetch', [ConfigBackupController::class, 'fetch']);
    Route::get('device-configs/{config}', [ConfigBackupController::class, 'show']);
    Route::get('device-configs/{config}/diff', [ConfigBackupController::class, 'diff']);
});
