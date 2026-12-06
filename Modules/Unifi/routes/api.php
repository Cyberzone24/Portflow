<?php

use Illuminate\Support\Facades\Route;
use Modules\Unifi\Http\Controllers\UnifiConsoleController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/unifi-consoles', [UnifiConsoleController::class, 'index']);
    Route::post('customers/{customer}/unifi-consoles', [UnifiConsoleController::class, 'store']);
    Route::patch('unifi-consoles/{console}', [UnifiConsoleController::class, 'update']);
    Route::delete('unifi-consoles/{console}', [UnifiConsoleController::class, 'destroy']);
    Route::post('unifi-consoles/{console}/sync', [UnifiConsoleController::class, 'sync']);
    Route::post('unifi-consoles/{console}/test', [UnifiConsoleController::class, 'test']);
});
