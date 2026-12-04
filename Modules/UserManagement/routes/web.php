<?php

use Illuminate\Support\Facades\Route;
use Modules\UserManagement\Http\Controllers\SpaLoginController;

// Anmeldung des Frontends (Sitzung + CSRF), gleiche Pfade wie Cybertools
Route::post('/login-spa', [SpaLoginController::class, 'login'])->name('login.spa');
Route::post('/logout-spa', [SpaLoginController::class, 'logout'])->name('logout.spa');
