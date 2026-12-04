<?php

namespace Modules\UserManagement\Services;

use LdapRecord\Models\Model as LdapModel;
use Modules\UserManagement\Ldap\Employee;

/**
 * Zugriff auf FreeIPA, gekapselt für Tests (im Test wird diese Klasse ersetzt).
 */
class LdapDirectory
{
    public function findByLogin(string $login): ?LdapModel
    {
        return Employee::query()
            ->orFilter(fn ($q) => $q->where('uid', '=', $login)->where('mail', '=', $login))
            ->first();
    }

    public function findByGuid(string $guid): ?LdapModel
    {
        return Employee::findByGuid($guid);
    }

    public function findByUsername(string $username): ?LdapModel
    {
        return Employee::query()->where('uid', '=', $username)->first();
    }

    /** Leeres Passwort wird nie gebunden (anonymer Bind wäre bei vielen Servern „erfolgreich“) */
    public function bind(LdapModel $entry, string $password): bool
    {
        if ($password === '') {
            return false;
        }

        return $entry->getConnection()->auth()->attempt($entry->getDn(), $password);
    }

    /** @return list<string> Gruppennamen (cn, klein geschrieben) */
    public function groupNames(LdapModel $entry): array
    {
        return collect($entry->groups()->get())
            ->map(function ($group) {
                $cn = $group instanceof LdapModel ? $group->getFirstAttribute('cn') : null;

                return is_array($cn) ? ($cn[0] ?? null) : $cn;
            })
            ->filter()
            ->map(fn ($cn) => mb_strtolower((string) $cn))
            ->values()
            ->all();
    }

    /** @return iterable<LdapModel> */
    public function allEmployees(): iterable
    {
        return Employee::query()->paginate(200);
    }
}
