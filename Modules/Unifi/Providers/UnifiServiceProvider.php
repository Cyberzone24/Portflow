<?php

namespace Modules\Unifi\Providers;

use App\Support\ModuleServiceProvider;
use Modules\Unifi\Console\UnifiProbeCommand;

class UnifiServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Unifi';

    protected string $configKey = 'unifi';

    protected array $commands = [UnifiProbeCommand::class];
}
