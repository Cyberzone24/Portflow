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
    ],

    // Nächtliche Prüfung aller Kunden (Uhrzeit, leer = aus); zusätzlich nach jedem Abgleich
    'nightly_at' => env('SECURITY_CHECK_AT', '02:17'),
    'check_after_sync' => (bool) env('SECURITY_CHECK_AFTER_SYNC', true),

    // Prüfläufe aufbewahren (Tage)
    'run_retention_days' => 180,
];
