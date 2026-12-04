<?php

use Illuminate\Support\Facades\Route;
use Modules\UserManagement\Http\Controllers\ApiTokenController;
use Modules\UserManagement\Http\Controllers\CurrentUserController;
use Modules\UserManagement\Http\Controllers\UserController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->group(function () {
    Route::get('user', CurrentUserController::class);

    Route::prefix('v1')->group(function () {
        Route::get('tokens', [ApiTokenController::class, 'index']);
        Route::post('tokens', [ApiTokenController::class, 'store']);
        Route::delete('tokens/{id}', [ApiTokenController::class, 'destroy'])->whereNumber('id');

        Route::get('users', [UserController::class, 'index']);
        Route::get('roles', [UserController::class, 'roles']);
        Route::patch('users/{user}', [UserController::class, 'update']);
    });
});
