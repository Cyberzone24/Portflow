<?php

namespace Modules\UserManagement\Console;

use Illuminate\Console\Command;
use Modules\UserManagement\Services\LdapAuthenticator;
use Modules\UserManagement\Services\LdapSyncService;

class LdapSyncCommand extends Command
{
    protected $signature = 'portflow:ldap-sync';

    protected $description = 'Mitarbeiter aus FreeIPA übernehmen (Sperren und Gruppenrollen abgleichen)';

    public function handle(LdapSyncService $sync): int
    {
        if (! LdapAuthenticator::enabled()) {
            $this->warn('LDAP ist nicht eingeschaltet (LDAP_ENABLED=true).');

            return self::FAILURE;
        }
        $stats = $sync->syncAll();
        $this->info("Übernommen: {$stats['imported']}, übersprungen: {$stats['skipped']}, Fehler: {$stats['errors']}");

        return $stats['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
