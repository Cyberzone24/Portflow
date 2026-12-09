<?php

use Illuminate\Support\Facades\Route;
use Modules\UserManagement\Http\Controllers\AccountController;
use Modules\UserManagement\Http\Controllers\ApiTokenController;
use Modules\UserManagement\Http\Controllers\CurrentUserController;
use Modules\UserManagement\Http\Controllers\RoleController;
use Modules\UserManagement\Http\Controllers\UserController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->group(function () {
    Route::get('user', CurrentUserController::class);

    Route::prefix('v1')->group(function () {
        Route::get('tokens', [ApiTokenController::class, 'index']);
        Route::post('tokens', [ApiTokenController::class, 'store']);
        Route::delete('tokens/{id}', [ApiTokenController::class, 'destroy'])->whereNumber('id');

        Route::patch('me/preferences', [AccountController::class, 'preferences']);
        Route::put('me/password', [AccountController::class, 'password']);

        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::patch('users/{user}', [UserController::class, 'update']);

        Route::get('roles', [RoleController::class, 'index']);
        Route::post('roles', [RoleController::class, 'store']);
        Route::put('roles/{name}', [RoleController::class, 'update']);
        Route::delete('roles/{name}', [RoleController::class, 'destroy']);
    });
});
