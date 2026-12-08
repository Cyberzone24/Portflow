<?php

use Modules\Security\Checks\Rules;

return [
    // Registrierte Prüfregeln (Reihenfolge = Anzeige)
    'rules' => [
        Rules\WlanOpen::class,
        Rules\WlanWeakEncryption::class,
        Rules\GuestWlanNotIsolated::class,
        Rules\ManagementInClientNetwork::class,
        Rules\FirmwareBehind::class,
        Rules\UnusedPortActive::class,
        Rules\UnknownClient::class,
        Rules\ScanInsecureService::class,
        Rules\ScanUnknownHost::class,
        Rules\VulnCve::class,
        Rules\VulnNuclei::class,
    ],

    // Nächtliche Prüfung aller Kunden (Uhrzeit, leer = aus); zusätzlich nach jedem Abgleich
    'nightly_at' => env('SECURITY_CHECK_AT', '02:17'),
    'check_after_sync' => (bool) env('SECURITY_CHECK_AFTER_SYNC', true),

    // CVE-Abgleich der Softwareversionen aus Schwachstellen-Scans gegen die NVD (services.nvd.nist.gov).
    // Ohne API-Schlüssel erlaubt die NVD 5 Anfragen je 30 s; mit Schlüssel 50. Ergebnisse gelten cache_days Tage.
    'cve' => [
        'enabled' => (bool) env('SECURITY_CVE_LOOKUP', true),
        'url' => env('NVD_API_URL', 'https://services.nvd.nist.gov/rest/json/cves/2.0'),
        'api_key' => env('NVD_API_KEY'),
        'cache_days' => 7,
        'retry_failed_hours' => 6,
        // Abstand zwischen Anfragen (Sekunden); null = automatisch nach Ratenlimit
        'request_interval' => null,
        'backoff_seconds' => 35,
        // Höchstdauer der Abfragen je Prüflauf (Sekunden); der Rest folgt beim nächsten Lauf
        'budget_seconds' => 900,
        // nmap-Hersteller/Produkt → NVD-Bezeichnung
        'aliases' => [
            'igor_sysoev:nginx' => 'f5:nginx',
            'nginx:nginx' => 'f5:nginx',
            'microsoft:iis' => 'microsoft:internet_information_services',
            'mysql:mysql' => 'oracle:mysql',
            'vsftpd:vsftpd' => 'beasts:vsftpd',
            'redislabs:redis' => 'redis:redis',
            'apache:apache_http_server' => 'apache:http_server',
        ],
    ],

    // Prüfläufe aufbewahren (Tage)
    'run_retention_days' => 180,
];
