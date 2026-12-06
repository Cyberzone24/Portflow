<?php

return [
    // Site Manager / Cloud Connector (Konsolen beim Kunden ohne Portfreigabe erreichen)
    'cloud_base_url' => env('UNIFI_CLOUD_BASE_URL', 'https://api.ui.com'),
    'timeout' => (int) env('UNIFI_TIMEOUT', 20),
    // Ablage der Probe-Berichte (storage/app/private/…)
    'probe_disk' => 'local',
    'probe_path' => 'unifi-probe',

    // Regelmäßiger Abgleich aller Konsolen mit sync_enabled (0 = aus, nur manuell)
    'sync_every_minutes' => (int) env('UNIFI_SYNC_EVERY_MINUTES', 30),
    // Client-Sichtungen (MAC an Port) so lange aufbewahren
    'node_retention_days' => (int) env('UNIFI_NODE_RETENTION_DAYS', 90),
    // Offizielle API: höchstens so viele Geräte-Details je Abgleich abrufen (eine Anfrage je Gerät)
    'max_device_details' => 300,
];
