<?php

use Illuminate\Support\Facades\Route;
use Modules\Sensors\Http\Controllers\ScanController;
use Modules\Sensors\Http\Controllers\SensorApiController;
use Modules\Sensors\Http\Controllers\SensorController;
use Modules\Sensors\Http\Middleware\AuthenticateSensor;

// Benutzer-API
Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/sensors', [SensorController::class, 'index']);
    Route::post('customers/{customer}/sensors', [SensorController::class, 'store']);
    Route::patch('sensors/{sensor}', [SensorController::class, 'update']);
    Route::delete('sensors/{sensor}', [SensorController::class, 'destroy']);
    Route::post('sensors/{sensor}/enrollment', [SensorController::class, 'enrollment']);
    Route::post('sensors/{sensor}/revoke', [SensorController::class, 'revoke']);
    Route::get('customers/{customer}/scan-policies', [SensorController::class, 'policies']);
    Route::put('customers/{customer}/scan-policies', [SensorController::class, 'savePolicy']);

    Route::get('customers/{customer}/scans', [ScanController::class, 'index']);
    Route::post('customers/{customer}/scans', [ScanController::class, 'store']);
    Route::get('customers/{customer}/scan-hosts', [ScanController::class, 'hosts']);
    Route::get('customers/{customer}/reports/runs', [ScanController::class, 'runs']);
    Route::get('scans/{job}', [ScanController::class, 'show']);
    Route::post('scans/{job}/cancel', [ScanController::class, 'cancel']);
});

// Maschinen-API der Sensoren (nur ausgehend vom Sensor)
Route::prefix('sensor/v1')->group(function () {
    Route::post('enroll', [SensorApiController::class, 'enroll'])->middleware('throttle:10,1');
    Route::middleware(AuthenticateSensor::class)->group(function () {
        Route::post('heartbeat', [SensorApiController::class, 'heartbeat']);
        Route::post('rotate', [SensorApiController::class, 'rotate']);
        Route::get('jobs/next', [SensorApiController::class, 'next']);
        Route::post('jobs/{job}/result', [SensorApiController::class, 'result']);
    });
});
