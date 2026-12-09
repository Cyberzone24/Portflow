<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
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
    }
}
