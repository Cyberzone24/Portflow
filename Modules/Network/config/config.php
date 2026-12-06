<?php

/*
 * Netzwerkdokumentation. Gerätetypen sind fest (statt Freitext wie in DEV), damit Durchreichen,
 * Infrastruktur und Endgeräte eindeutig unterschieden werden.
 */
return [
    // Durchreiche: ein Port hat zwei Verbindungen (z. B. Patchpanel: Switch und Dose)
    'passthrough_types' => ['patchpanel', 'net_outlet', 'coupler'],

    // Geräte, die selbst beobachtet werden (UniFi, SNMP) und LLDP sprechen
    'infrastructure_types' => ['switch', 'router', 'firewall', 'access_point', 'gateway'],

    // Typen, an denen das CLI per LLDP einen Switch-Port auflöst
    'lldp_switch_types' => ['switch', 'router', 'firewall', 'gateway'],

    'device_types' => [
        'switch' => 'Switch',
        'router' => 'Router',
        'firewall' => 'Firewall',
        'gateway' => 'Gateway',
        'access_point' => 'Access Point',
        'patchpanel' => 'Patchpanel',
        'net_outlet' => 'Netzwerkdose',
        'coupler' => 'Kupplung',
        'server' => 'Server',
        'storage' => 'Storage',
        'desktop' => 'Desktop',
        'notebook' => 'Notebook',
        'thinclient' => 'Thin Client',
        'phone' => 'Telefon',
        'printer' => 'Drucker',
        'camera' => 'Kamera',
        'iot' => 'IoT/Sensor',
        'pdu' => 'PDU',
        'ups' => 'USV',
        'other' => 'Sonstiges',
    ],

    // Port-Typen (DEV: Zahlencodes 0–99)
    'port_types' => [
        'rj45' => 'RJ45', 'sfp' => 'SFP/SFP+', 'qsfp' => 'QSFP', 'mpo' => 'MPO', 'lc' => 'LC', 'sc' => 'SC',
        'mgmt' => 'Management', 'console' => 'Konsole', 'c14' => 'C14', 'c20' => 'C20', 'bnc' => 'BNC', 'other' => 'Sonstiges',
    ],

    'statuses' => ['active' => 'Aktiv', 'deactivated' => 'Deaktiviert', 'offline' => 'Offline', 'unused' => 'Ungenutzt'],

    // Kabeltyp für neu erfasste Verbindungen, falls der Standort keinen eigenen hat (DEV: fest „Cat 6a“, B-19)
    'default_cable_type' => env('PORTFLOW_DEFAULT_CABLE_TYPE', 'Cat 6a'),

    // Port gilt als „stale“, wenn er so lange nicht aktiv war (DEV: 14 Tage)
    'stale_after_days' => 14,

    'trace_max_hops' => 16,
];
