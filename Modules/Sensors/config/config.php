<?php

return [
    // Gültigkeit eines Enrollment-Tokens
    'enrollment_hours' => 24,

    // Ohne Heartbeat so lange gilt ein Sensor als offline
    'offline_after_seconds' => 180,

    // Long-Polling: so lange hält der Master die Anfrage nach Jobs offen (Sekunden, 0 = sofort antworten)
    'poll_wait_seconds' => (int) env('SENSOR_POLL_WAIT', 20),

    // Jobs, die so lange niemand abholt, verfallen; laufende Jobs ohne Ergebnis gelten danach als fehlgeschlagen
    'queued_ttl_hours' => 24,
    'running_timeout_minutes' => 120,

    // Größe eines Discovery-Jobs (Adressen insgesamt) und Standardwerte
    'discovery' => [
        'max_addresses' => 4096,
        'top_ports' => 100,
        'max_rate' => 300,
    ],

    // Schwachstellen-Scan: volle Versionserkennung (CPE) und, falls der Sensor es kann, Nuclei auf Web-Diensten
    'vulnerability' => [
        'max_addresses' => 1024,
        'top_ports' => 1000,
        'nuclei' => (bool) env('SENSOR_NUCLEI', true),
        // volle Versionserkennung und Nuclei dauern deutlich länger als eine Discovery
        'running_timeout_minutes' => 480,
    ],

    // Discovery-Ergebnisse aufbewahren (Tage ohne Sichtung)
    'host_retention_days' => 180,
];
