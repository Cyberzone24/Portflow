<?php

// Token-API von Cybertools (/api/v1). Zugang in Cybertools: Einstellungen → Integrationen → API-Zugänge.
// Rechte: customers:read, contacts:read, inventory:read, contracts:read, documentation-links:write
$url = rtrim((string) env('CYBERTOOLS_URL', ''), '/');
$token = (string) env('CYBERTOOLS_TOKEN', '');

return [
    'enabled' => $url !== '' && $token !== '' && filter_var(env('CYBERTOOLS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'url' => $url,
    'token' => $token,
    'timeout' => (int) env('CYBERTOOLS_TIMEOUT', 20),
    'per_page' => 200,
    // Wartezeiten (ms) zwischen Wiederholungen bei 429/5xx/Verbindungsfehlern
    'retry_sleep_ms' => [1000, 3000, 8000],
    // Abgleich alle n Minuten (Scheduler)
    'sync_every_minutes' => (int) env('CYBERTOOLS_SYNC_MINUTES', 15),
    // Doku-Link „Netzwerkdokumentation → Portflow“ auf der Kundenseite in Cybertools setzen
    'push_documentation_links' => filter_var(env('CYBERTOOLS_PUSH_LINKS', true), FILTER_VALIDATE_BOOLEAN),
    'documentation_link_title' => env('CYBERTOOLS_LINK_TITLE', 'Netzwerkdoku (Portflow)'),
    // Nur diese Partnerrollen werden übernommen (Cybertools führt auch Lieferanten); null = ohne Detaildaten
    'import_roles' => ['customer', null],
];
