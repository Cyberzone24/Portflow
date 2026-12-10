<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // OpenAPI nur unter /api/openapi.json (Caddy leitet nur /api an PHP), die Ansicht liegt im Frontend
        Scramble::ignoreDefaultRoutes();
    }

    public function boot(): void
    {
        Scramble::configure()->withDocumentTransformers(fn (OpenApi $openApi) => $openApi->secure(
            SecurityScheme::http('bearer')->as('token')->setDescription('API-Token aus Konto → API-Tokens bzw. Sensor-Token für /sensor/v1')
        ));
        Scramble::registerJsonSpecificationRoute('api/openapi.json');

        // Verlauf und Protokolle nach den Aufbewahrungsfristen löschen (#24, config/portflow.php → retention)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('portflow:stats')->dailyAt('02:50')->name('portflow-stats')->withoutOverlapping(60);
            $schedule->command('portflow:cleanup')->dailyAt('03:50')->name('portflow-cleanup')->withoutOverlapping(60);
        });
    }
}
