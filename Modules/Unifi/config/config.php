<?php

return [
    // Site Manager / Cloud Connector (Konsolen beim Kunden ohne Portfreigabe erreichen)
    'cloud_base_url' => env('UNIFI_CLOUD_BASE_URL', 'https://api.ui.com'),
    'timeout' => (int) env('UNIFI_TIMEOUT', 20),
    // Ablage der Probe-Berichte (storage/app/private/…)
    'probe_disk' => 'local',
    'probe_path' => 'unifi-probe',
];
