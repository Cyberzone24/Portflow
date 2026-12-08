<?php

namespace Modules\Automation\Providers;

use App\Support\ModuleServiceProvider;
use Modules\Automation\Services\AutomationJobs;
use Modules\Sensors\Services\SensorJobs;

class AutomationServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Automation';

    protected string $configKey = 'automation';

    public function boot(): void
    {
        parent::boot();
        SensorJobs::register(AutomationJobs::TYPE, AutomationJobs::class);
    }
}
