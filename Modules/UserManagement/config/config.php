<?php

/*
 * Anmeldung gegen FreeIPA wie in Cybertools: dieselben Konten, getrennte Sitzungen.
 * Verbindungsdaten stehen in config/ldap.php (LDAP_HOST, LDAP_BASE_DN, LDAP_USERNAME, …).
 */

$parseGroups = static function (?string $value): array {
    // Format: "gruppe-a:Rolle1|Rolle2,gruppe-b:Rolle3"
    $map = [];
    foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $pair) {
        [$group, $roles] = array_pad(explode(':', $pair, 2), 2, '');
        if ($group !== '' && $roles !== '') {
            $map[mb_strtolower($group)] = array_values(array_filter(array_map('trim', explode('|', $roles))));
        }
    }

    return $map;
};

return [
    'ldap' => [
        'enabled' => (bool) env('LDAP_ENABLED', false),
        // Dienstkonten (uid-Muster), die sich nie anmelden
        'exclude_users' => array_filter(array_map('trim', explode(',', (string) env('LDAP_EXCLUDE_USERS', 'svc*,service*,sa_*')))),
    ],

    'ldap_roles' => [
        // FreeIPA-Gruppe → Rollen. Nur zugeordnete Rollen werden beim Login angepasst, andere bleiben.
        'groups' => $parseGroups(env('PORTFLOW_LDAP_ROLE_GROUPS', '')),
        // Rollen für neu importierte Benutzer (einmalig)
        'default_roles' => array_filter(array_map('trim', explode(',', (string) env('PORTFLOW_LDAP_DEFAULT_ROLES', 'Leser')))),
    ],

    'login' => [
        'max_attempts' => 5,
        'decay_seconds' => 60,
    ],
];
