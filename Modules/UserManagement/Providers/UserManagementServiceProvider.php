<?php

namespace Modules\UserManagement\Providers;

use App\Support\ModuleServiceProvider;
use Modules\UserManagement\Console\CreateAdminCommand;
use Modules\UserManagement\Console\LdapSyncCommand;

class UserManagementServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'UserManagement';

    protected string $configKey = 'usermanagement';

    protected array $commands = [
        CreateAdminCommand::class,
        LdapSyncCommand::class,
    ];
}
