<?php

namespace Modules\UserManagement\Support;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rechte und Standardrollen. Kundenbezug: Ohne „customers.view-all“ sieht ein Benutzer nur
 * die ihm zugeordneten Kunden (Tabelle customer_user).
 */
final class Permissions
{
    public const CUSTOMERS_VIEW_ALL = 'customers.view-all';

    public const CUSTOMERS_MANAGE = 'customers.manage';

    public const SITES_MANAGE = 'sites.manage';

    public const NETWORK_WRITE = 'network.write';

    public const INTEGRATIONS_MANAGE = 'integrations.manage';

    public const USERS_MANAGE = 'users.manage';

    public const SECURITY_MANAGE = 'security.manage';

    public const AUTOMATION_EXECUTE = 'automation.execute';

    public const ALL = [
        self::CUSTOMERS_VIEW_ALL => 'Alle Kunden sehen',
        self::CUSTOMERS_MANAGE => 'Kunden verwalten und Benutzern zuordnen',
        self::SITES_MANAGE => 'Standorte verwalten',
        self::NETWORK_WRITE => 'Netzwerkdokumentation bearbeiten',
        self::INTEGRATIONS_MANAGE => 'Integrationen (Cybertools, UniFi, SNMP, SSH-Zugänge) verwalten',
        self::USERS_MANAGE => 'Benutzer und Rollen verwalten',
        self::SECURITY_MANAGE => 'Sicherheitsprüfung: Befunde bewerten, Regeln und Sensoren verwalten',
        self::AUTOMATION_EXECUTE => 'Konfigurationsänderungen auf Geräten ausführen (SSH)',
    ];

    public const ROLE_ADMIN = 'Administrator';

    public const ROLE_TECHNICIAN = 'Techniker';

    public const ROLE_READER = 'Leser';

    /** Rolle → Rechte */
    public const ROLES = [
        self::ROLE_ADMIN => [
            self::CUSTOMERS_VIEW_ALL, self::CUSTOMERS_MANAGE, self::SITES_MANAGE, self::NETWORK_WRITE,
            self::INTEGRATIONS_MANAGE, self::USERS_MANAGE, self::SECURITY_MANAGE, self::AUTOMATION_EXECUTE,
        ],
        self::ROLE_TECHNICIAN => [self::CUSTOMERS_VIEW_ALL, self::SITES_MANAGE, self::NETWORK_WRITE, self::SECURITY_MANAGE, self::AUTOMATION_EXECUTE],
        self::ROLE_READER => [],
    ];

    /** Legt Rechte und Rollen an (idempotent) und setzt die Rechte der Standardrollen */
    public static function seed(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (array_keys(self::ALL) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        foreach (self::ROLES as $role => $permissions) {
            Role::findOrCreate($role, 'web')->syncPermissions($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
