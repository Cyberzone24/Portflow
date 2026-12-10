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

    /*
     * Aufbewahrung in Tagen (#24), 0 = nie löschen. portflow:cleanup läuft täglich, Vorschau mit --dry-run.
     * Dokumentation (Geräte, Ports, Verbindungen, Befunde) wird nie gelöscht, nur Verlauf und Protokolle.
     */
    'retention' => [
        'journal' => (int) env('RETENTION_JOURNAL_DAYS', 730),              // Änderungsjournal je Kunde
        'activity' => (int) env('RETENTION_ACTIVITY_DAYS', 365),            // Benutzer-, Rollen- und Anmeldeprotokoll
        'notifications' => (int) env('RETENTION_NOTIFICATIONS_DAYS', env('NOTIFICATIONS_RETENTION_DAYS', 90)), // nur gelesene
        'sensor_jobs' => (int) env('RETENTION_SENSOR_JOBS_DAYS', 90),       // abgeschlossene Sensor-Jobs inkl. Ergebnis
        'automation' => (int) env('RETENTION_AUTOMATION_DAYS', 365),        // abgeschlossene Automation-Änderungen
        'check_runs' => (int) env('RETENTION_CHECK_RUNS_DAYS', 180),        // Läufe der Konfigurationsprüfung
        'scan_results' => (int) env('RETENTION_SCAN_RESULTS_DAYS', 180),    // nicht mehr gesehene Hosts und Schwachstellen
        'stats' => (int) env('RETENTION_STATS_DAYS', 730),                  // Tageswerte für den Statistik-Verlauf
    ],

    // Fähigkeiten (Abilities), die ein persönlicher API-Token haben kann (z. B. für das CLI)
    'token_abilities' => [
        'read' => 'Lesen',
        'write' => 'Schreiben (Verkabelung, Standorte)',
    ],
];
