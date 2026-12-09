#!/bin/sh
# Portflow-Container: eine Rolle je Container – web (Standard), queue, scheduler; oder ein beliebiger Befehl
set -e
cd /app

role="${1:-web}"
export PORTFLOW_ROLE="$role"

wait_for_db() {
  i=0
  until php -r 'try { new PDO("pgsql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: 5432).";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); } catch (Throwable $e) { exit(1); }' 2>/dev/null; do
    i=$((i + 1))
    [ "$i" -ge 60 ] && { echo "Datenbank nicht erreichbar." >&2; exit 1; }
    sleep 2
  done
}

prepare() {
  [ -n "$APP_KEY" ] || { echo "APP_KEY fehlt (php artisan key:generate --show)." >&2; exit 1; }
  mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
  wait_for_db
  # Konfiguration und Routen zwischenspeichern (Umgebung kommt aus dem Container)
  php artisan optimize --quiet
}

case "$role" in
  web)
    prepare
    # Erststart bzw. Update: Datenbank migrieren (Rollen und Rechte gehören zum Schema)
    if [ "${PORTFLOW_AUTO_MIGRATE:-1}" = "1" ]; then php artisan migrate --force; fi
    # OpenAPI-Beschreibung einmal erzeugen statt bei jedem Abruf (#75); Fehler blockieren den Start nicht
    php artisan scramble:cache --quiet || echo "Hinweis: OpenAPI-Beschreibung nicht zwischengespeichert" >&2
    exec frankenphp run --config /etc/frankenphp/Caddyfile
    ;;
  queue)
    prepare
    exec php artisan queue:work --sleep=3 --tries=3 --max-time=3600 --memory=256
    ;;
  scheduler)
    prepare
    exec php artisan schedule:work
    ;;
  *)
    exec "$@"
    ;;
esac
