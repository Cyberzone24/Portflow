<?php

namespace Modules\UserManagement\Services;

use App\Models\User;
use Illuminate\Support\Str;
use LdapRecord\Models\Model as LdapModel;
use Spatie\Permission\Models\Role;

/**
 * Übernimmt FreeIPA-Konten als lokale Benutzer (Verknüpfung über ipaUniqueID) und gleicht
 * die per Gruppenzuordnung verwalteten Rollen ab.
 */
class LdapSyncService
{
    public function __construct(protected LdapDirectory $directory) {}

    public static function isExcludedUsername(?string $username): bool
    {
        foreach (config('usermanagement.ldap.exclude_users', []) as $pattern) {
            if ($username !== null && Str::is(mb_strtolower($pattern), mb_strtolower($username))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{imported:int, skipped:int, errors:int} */
    public function syncAll(): array
    {
        $stats = ['imported' => 0, 'skipped' => 0, 'errors' => 0];
        foreach ($this->directory->allEmployees() as $entry) {
            try {
                if (self::isExcludedUsername($entry->getFirstAttribute('uid'))) {
                    $stats['skipped']++;

                    continue;
                }
                $this->importUser($entry);
                $stats['imported']++;
            } catch (\Throwable $e) {
                report($e);
                $stats['errors']++;
            }
        }

        return $stats;
    }

    public function importUser(LdapModel $entry): User
    {
        $guid = $entry->getFirstAttribute($entry->getGuidKey());
        $username = (string) $entry->getFirstAttribute('uid');

        $user = User::query()
            ->where(fn ($q) => $q->where('ldap_guid', $guid)->orWhere('username', $username))
            ->first() ?? new User;

        $isNew = ! $user->exists;
        $user->ldap_guid = $guid;
        $user->username = $username;
        $user->name = (string) ($entry->getFirstAttribute('cn') ?: $username);
        $user->email = $entry->getFirstAttribute('mail') ?: null;
        // In FreeIPA gesperrt oder Dienstkonto → lokal deaktiviert
        $user->is_active = strtoupper((string) $entry->getFirstAttribute('nsaccountlock')) !== 'TRUE'
            && ! self::isExcludedUsername($username);
        if ($isNew) {
            // Zufallspasswort: lokale Anmeldung ist für LDAP-Benutzer standardmäßig aus
            $user->password = Str::random(48);
            $user->is_local_login_allowed = false;
        }
        $user->save();

        $this->syncRoles($user, $entry, $isNew);

        return $user;
    }

    protected function syncRoles(User $user, LdapModel $entry, bool $isNew): void
    {
        $config = config('usermanagement.ldap_roles', []);
        if ($isNew && ! empty($config['default_roles'])) {
            $user->assignRole(Role::whereIn('name', $config['default_roles'])->get());
        }

        $mapping = $config['groups'] ?? [];
        if (! $mapping) {
            return; // ohne Zuordnung werden Rollen nur in Portflow gepflegt
        }

        $groups = $this->directory->groupNames($entry);
        $managed = collect($mapping)->flatten()->unique();
        $wanted = collect($mapping)
            ->filter(fn ($roles, $group) => in_array(mb_strtolower((string) $group), $groups, true))
            ->flatten()
            ->unique();

        // Nur die per Gruppe verwalteten Rollen ändern, von Hand vergebene bleiben
        foreach (Role::whereIn('name', $managed)->get() as $role) {
            if ($wanted->contains($role->name)) {
                $user->assignRole($role);
            } elseif ($user->hasRole($role)) {
                $user->removeRole($role);
            }
        }
    }
}
