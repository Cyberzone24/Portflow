<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Gemeinsame Grundlage der Modul-Provider: Konfiguration, Migrationen, Routen und Befehle
 * aus dem festen Modul-Aufbau laden (Modules/<Name>/{config,Database/Migrations,routes}).
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /** Name des Modulordners, z. B. „Customers“ */
    protected string $name;

    /** Konfigurationsschlüssel, z. B. „customers“ → config('customers.…') */
    protected string $configKey;

    /** @var list<class-string> Artisan-Befehle des Moduls */
    protected array $commands = [];

    public function register(): void
    {
        $config = $this->modulePath('config/config.php');
        if (is_file($config)) {
            $this->mergeConfigFrom($config, $this->configKey);
        }
    }

    public function boot(): void
    {
        $migrations = $this->modulePath('Database/Migrations');
        if (is_dir($migrations)) {
            $this->loadMigrationsFrom($migrations);
        }

        if ($this->app->runningInConsole() && $this->commands) {
            $this->commands($this->commands);
        }

        if (! $this->app->routesAreCached()) {
            $api = $this->modulePath('routes/api.php');
            if (is_file($api)) {
                Route::middleware('api')->prefix('api')->group($api);
            }
            $web = $this->modulePath('routes/web.php');
            if (is_file($web)) {
                Route::middleware('web')->group($web);
            }
        }
    }

    protected function modulePath(string $path = ''): string
    {
        return base_path('Modules/'.$this->name.($path !== '' ? '/'.$path : ''));
    }
}
