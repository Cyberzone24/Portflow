<?php

use Illuminate\Support\Facades\Route;
use Modules\Cybertools\Http\Controllers\CybertoolsStatusController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1/integrations/cybertools')->group(function () {
    Route::get('/', [CybertoolsStatusController::class, 'show']);
    Route::post('sync', [CybertoolsStatusController::class, 'sync']);
});
