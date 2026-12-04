<?php

namespace Modules\UserManagement\Ldap;

use LdapRecord\Models\FreeIPA\User;

/**
 * Mitarbeiter aus FreeIPA (cn=users,cn=accounts,…). Eindeutige Kennung ist ipaUniqueID,
 * Gruppen kommen über das member-Attribut. Gleiches Modell wie in Cybertools.
 */
class Employee extends User
{
    protected ?string $connection = 'default';

    /** Unveränderliche Kennung des Kontos (FreeIPA: ipaUniqueID) */
    public function getGuid(): ?string
    {
        return $this->getFirstAttribute($this->getGuidKey());
    }

    /** In FreeIPA gesperrte Konten (nsAccountLock) werden lokal deaktiviert */
    public function isDisabled(): bool
    {
        return strtoupper((string) $this->getFirstAttribute('nsaccountlock')) === 'TRUE';
    }
}
