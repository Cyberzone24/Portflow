<?php

use App\Http\Controllers\StatsController;
use Illuminate\Support\Facades\Route;

// Die fachlichen Routen liegen in den Modulen (Modules/*/routes/api.php).
Route::get('version', fn () => ['name' => 'Portflow', 'version' => config('portflow.version')]);

// Modulübergreifend: Kennzahlen je Kunde (#20)
Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('customers/{customer}/stats', [StatsController::class, 'show']);
});
