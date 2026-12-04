<?php

namespace Modules\UserManagement\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use LdapRecord\Models\Model as LdapModel;

/**
 * Prüft Passwörter per LDAP-Bind gegen FreeIPA. Passwörter werden nie lokal gespeichert.
 */
class LdapAuthenticator
{
    public function __construct(
        protected LdapDirectory $directory,
        protected LdapSyncService $sync,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('usermanagement.ldap.enabled');
    }

    /** Bind-Versuch für einen bereits importierten Benutzer; Stammdaten und Rollen werden dabei abgeglichen */
    public function attempt(User $user, string $password): bool
    {
        $entry = $this->findEntryForUser($user);
        if (! $entry || ! $this->bind($entry, $password)) {
            return false;
        }
        $this->sync->importUser($entry);

        return true;
    }

    /** Erster Login: im LDAP suchen, Passwort prüfen und lokal anlegen (inkl. Rollen) */
    public function attemptAndImport(string $login, string $password): ?User
    {
        try {
            $entry = $this->directory->findByLogin($login);
        } catch (\Throwable $e) {
            Log::warning('LDAP-Suche beim Login fehlgeschlagen.', ['error' => $e->getMessage()]);

            return null;
        }

        if (! $entry || ! $this->bind($entry, $password)) {
            return null;
        }

        return $this->sync->importUser($entry);
    }

    protected function findEntryForUser(User $user): ?LdapModel
    {
        try {
            if ($user->ldap_guid && $entry = $this->directory->findByGuid($user->ldap_guid)) {
                return $entry;
            }

            return $this->directory->findByUsername($user->username);
        } catch (\Throwable $e) {
            Log::warning('LDAP-Benutzer konnte nicht gelesen werden.', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    protected function bind(LdapModel $entry, string $password): bool
    {
        try {
            return $this->directory->bind($entry, $password);
        } catch (\Throwable $e) {
            Log::warning('LDAP-Bind fehlgeschlagen.', ['dn' => $entry->getDn(), 'error' => $e->getMessage()]);

            return false;
        }
    }
}
