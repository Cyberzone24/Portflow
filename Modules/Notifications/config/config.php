<?php

return [
    // Kanäle: Mail über die Laravel-Mail-Konfiguration (MAIL_*), Telegram über einen Bot (Chat-ID je Benutzer)
    'mail' => (bool) env('NOTIFICATIONS_MAIL', true),
    'telegram_bot_token' => env('TELEGRAM_BOT_TOKEN'),
    'telegram_api' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),

    // Stufe für Benutzer ohne eigene Einstellung: off, minimal, progress, all
    'default_level' => env('NOTIFICATIONS_DEFAULT_LEVEL', 'minimal'),

    // Gleiches Ereignis (gleicher Schlüssel) höchstens einmal in diesem Zeitraum
    'debounce_minutes' => (int) env('NOTIFICATIONS_DEBOUNCE_MINUTES', 60),

    // Befunde ab diesem Schweregrad melden (critical, high, medium, low)
    'finding_min_severity' => env('NOTIFICATIONS_FINDING_SEVERITY', 'high'),

    // Tageszusammenfassung (Uhrzeit in APP_TIMEZONE); null = aus
    'daily_at' => env('NOTIFICATIONS_DAILY_AT', '07:30'),
    'daily_skip_empty' => (bool) env('NOTIFICATIONS_DAILY_SKIP_EMPTY', true),

    // In der Oberfläche gelesene Benachrichtigungen nach X Tagen löschen
    'retention_days' => (int) env('NOTIFICATIONS_RETENTION_DAYS', 90),
];
