<?php

return [
    // Abfrageintervall je Gerät (Minuten), änderbar je Gerät; der Planer prüft alle 5 Minuten, welche Geräte fällig sind
    'interval_minutes' => (int) env('SNMP_INTERVAL_MINUTES', 60),

    // Zeitüberschreitung je Anfrage (Sekunden) und Wiederholungen
    'timeout' => 3,
    'retries' => 1,

    // Höchstens so viele Zeilen je Teilbaum (große MAC-Tabellen)
    'max_rows' => 50000,

    // Ports mit mehr gelernten MACs gelten als Uplink: keine Client-Sichtungen dort
    'uplink_mac_threshold' => 16,

    // Client-Sichtungen (MAC an Port) aufbewahren
    'node_retention_days' => 90,
];
