<?php

namespace Modules\Network\Providers;

use App\Models\User;
use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Modules\Customers\Models\Customer;
use Modules\Network\Console\ImportLegacyCommand;
use Modules\Network\Console\PruneAttachmentsCommand;
use Modules\Network\Models\Attachment;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Policies\NetworkObjectPolicy;

class NetworkServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Network';

    protected string $configKey = 'network';

    protected array $commands = [ImportLegacyCommand::class, PruneAttachmentsCommand::class];

    public function boot(): void
    {
        parent::boot();
        foreach ([Location::class, Device::class, DevicePort::class, Connection::class, Vlan::class, IpRange::class, Wlan::class, Attachment::class] as $model) {
            Gate::policy($model, NetworkObjectPolicy::class);
        }
        // Netzwerkdoku eines Kunden bearbeiten (anlegen, Workflows)
        Gate::define('editNetwork', fn (User $user, Customer $customer) => NetworkObjectPolicy::canEdit($user, $customer));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('attachments:prune')->dailyAt('03:40')->name('attachments-prune')->withoutOverlapping(60);
        });
    }
}
