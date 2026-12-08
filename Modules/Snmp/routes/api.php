<?php

use Illuminate\Support\Facades\Route;
use Modules\Snmp\Http\Controllers\SnmpTargetController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/snmp-targets', [SnmpTargetController::class, 'index']);
    Route::post('customers/{customer}/snmp-targets', [SnmpTargetController::class, 'store']);
    Route::patch('snmp-targets/{target}', [SnmpTargetController::class, 'update']);
    Route::delete('snmp-targets/{target}', [SnmpTargetController::class, 'destroy']);
    Route::post('snmp-targets/{target}/poll', [SnmpTargetController::class, 'poll']);
    Route::get('customers/{customer}/reports/unknown-interfaces', [SnmpTargetController::class, 'unknownInterfaces']);
});
