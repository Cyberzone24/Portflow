<?php

use Illuminate\Support\Facades\Route;

// Die fachlichen Routen liegen in den Modulen (Modules/*/routes/api.php).
Route::get('version', fn () => ['name' => 'Portflow', 'version' => config('portflow.version')]);
