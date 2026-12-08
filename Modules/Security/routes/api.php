<?php

use Illuminate\Support\Facades\Route;
use Modules\Security\Http\Controllers\FindingController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/security', [FindingController::class, 'summary']);
    Route::get('customers/{customer}/security/findings', [FindingController::class, 'index']);
    Route::post('customers/{customer}/security/check', [FindingController::class, 'run']);
    Route::patch('customers/{customer}/security/rules/{rule}', [FindingController::class, 'updateRule']);
    Route::post('security/findings/{finding}/accept', [FindingController::class, 'accept']);
    Route::post('security/findings/{finding}/reopen', [FindingController::class, 'reopen']);
});
