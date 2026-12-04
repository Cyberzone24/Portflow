<?php

use Illuminate\Support\Facades\Route;
use Modules\Unifi\Http\Controllers\UnifiConsoleController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/unifi-consoles', [UnifiConsoleController::class, 'index']);
    Route::post('customers/{customer}/unifi-consoles', [UnifiConsoleController::class, 'store']);
    Route::delete('unifi-consoles/{console}', [UnifiConsoleController::class, 'destroy']);
    Route::post('unifi-consoles/{console}/test', [UnifiConsoleController::class, 'test']);
});
