<?php

return [
    // Öffentliche Adresse des Frontends (für Links, z. B. Doku-Links in Cybertools)
    'frontend_url' => rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost')), '/'),

    // VERSION wird beim Bauen des Docker-Abbilds geschrieben
    'version' => env('PORTFLOW_VERSION') ?: (is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : 'dev'),

    /*
     * Kunden lokal anlegen: Nur ohne Cybertools-Anbindung sinnvoll. Mit Anbindung ist Cybertools führend
     * und Portflow legt keine Kunden selbst an. null = automatisch (erlaubt, solange Cybertools aus ist).
     */
    'allow_local_customers' => env('PORTFLOW_ALLOW_LOCAL_CUSTOMERS'),

    /*
     * Zeitzone für Ausgaben des Servers (Mails, Telegram) und für geplante Aufgaben. Gespeichert wird in UTC.
     * Die Oberfläche nutzt die Zeitzone des Browsers oder die im Konto gewählte.
     */
    'timezone' => env('PORTFLOW_TIMEZONE', 'Europe/Berlin'),

    // Mindestlänge für Passwörter lokaler Konten
    'password_min' => 12,

    // Fähigkeiten (Abilities), die ein persönlicher API-Token haben kann (z. B. für das CLI)
    'token_abilities' => [
        'read' => 'Lesen',
        'write' => 'Schreiben (Verkabelung, Standorte)',
    ],
];
