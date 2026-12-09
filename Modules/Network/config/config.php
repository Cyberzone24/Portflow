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
        'blindpanel' => 'Blindpanel',
        'other' => 'Sonstiges',
    ],

    // Port-Typen (DEV: Zahlencodes 0–99)
    'port_types' => [
        'rj45' => 'RJ45', 'sfp' => 'SFP/SFP+', 'qsfp' => 'QSFP', 'mpo' => 'MPO', 'lc' => 'LC', 'sc' => 'SC',
        'mgmt' => 'Management', 'console' => 'Konsole', 'bnc' => 'BNC',
        // Strom: Eingänge (C14, C20) und Abgänge (C13, C19, Schuko, CEE) z. B. an PDU und USV
        'c14' => 'C14 (Eingang)', 'c20' => 'C20 (Eingang)', 'c13' => 'C13 (Abgang)', 'c19' => 'C19 (Abgang)', 'schuko' => 'Schuko', 'cee' => 'CEE (3-phasig)',
        'other' => 'Sonstiges',
    ],

    /*
     * Standardports je Gerätetyp beim Anlegen (Gruppen wie in PortNames::generate). Die Oberfläche schlägt sie
     * vor; per API gelten sie mit „default_ports: true“, falls weder Ports noch Vorlage angegeben sind.
     */
    'default_ports' => [
        'switch' => [['count' => 24, 'prefix' => 'Port ', 'start' => 1], ['count' => 4, 'prefix' => 'SFP ', 'start' => 1, 'type' => 'sfp']],
        'router' => [['count' => 8, 'prefix' => 'Port ', 'start' => 1]],
        'firewall' => [['count' => 8, 'prefix' => 'Port ', 'start' => 1]],
        'gateway' => [['count' => 8, 'prefix' => 'Port ', 'start' => 1]],
        'access_point' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'patchpanel' => [['count' => 24, 'prefix' => '', 'start' => 1, 'pad' => 2]],
        'net_outlet' => [['count' => 2, 'prefix' => '', 'start' => 1]],
        'coupler' => [['count' => 2, 'prefix' => '', 'start' => 1]],
        'server' => [['count' => 2, 'prefix' => 'eth', 'start' => 0], ['count' => 1, 'prefix' => 'mgmt', 'start' => 0, 'type' => 'mgmt'], ['count' => 2, 'prefix' => 'PSU ', 'start' => 1, 'type' => 'c14']],
        'storage' => [['count' => 2, 'prefix' => 'eth', 'start' => 0], ['count' => 2, 'prefix' => 'PSU ', 'start' => 1, 'type' => 'c14']],
        'desktop' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'notebook' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'thinclient' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'phone' => [['count' => 1, 'prefix' => 'LAN', 'start' => 1], ['count' => 1, 'prefix' => 'PC', 'start' => 1]],
        'printer' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'camera' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'iot' => [['count' => 1, 'prefix' => 'eth', 'start' => 0]],
        'pdu' => [['count' => 1, 'prefix' => 'IN ', 'start' => 1, 'type' => 'c20'], ['count' => 8, 'prefix' => 'OUT ', 'start' => 1, 'type' => 'c13']],
        'ups' => [['count' => 1, 'prefix' => 'IN ', 'start' => 1, 'type' => 'c20'], ['count' => 6, 'prefix' => 'OUT ', 'start' => 1, 'type' => 'c13'], ['count' => 1, 'prefix' => 'mgmt', 'start' => 0, 'type' => 'mgmt']],
    ],

    // Medien, die sich verbinden lassen (Verbindungsvorschläge)
    'port_media' => [
        'copper' => ['rj45', 'mgmt'],
        'fiber' => ['sfp', 'qsfp', 'mpo', 'lc', 'sc'],
        'power' => ['c13', 'c14', 'c19', 'c20', 'schuko', 'cee'],
    ],

    'statuses' => ['active' => 'Aktiv', 'deactivated' => 'Deaktiviert', 'offline' => 'Offline', 'unused' => 'Ungenutzt'],

    // Kabeltyp für neu erfasste Verbindungen, falls der Standort keinen eigenen hat (DEV: fest „Cat 6a“, B-19)
    'default_cable_type' => env('PORTFLOW_DEFAULT_CABLE_TYPE', 'Cat 6a'),

    // Port gilt als „stale“, wenn er so lange nicht aktiv war (DEV: 14 Tage)
    'stale_after_days' => 14,

    'trace_max_hops' => 16,

    /*
     * Anhänge an Geräten und Orten (Fotos, Datenblätter, Konfigurationen). Dateien liegen auf einem
     * nicht öffentlichen Laufwerk und werden nur über die API mit Rechteprüfung ausgeliefert (DEV B-08).
     */
    'attachments' => [
        'disk' => env('ATTACHMENTS_DISK', 'local'),
        'max_kb' => (int) env('ATTACHMENTS_MAX_KB', 20480),
        // Erlaubte Dateiendungen; SVG und HTML bewusst nicht (Skripte im Browser)
        'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf', 'txt', 'log', 'csv', 'json', 'xml', 'yaml', 'yml', 'cfg', 'conf',
            'zip', '7z', 'gz', 'tar', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'vsdx', 'drawio', 'pcap', 'pcapng'],
        // Im Browser angezeigt (Vorschau); alles andere nur als Download
        'inline_mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'],
        'per_object' => 100,
    ],
];
