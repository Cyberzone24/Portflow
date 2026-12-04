<?php

namespace Modules\Unifi\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiClient;
use Modules\Unifi\Services\UnifiProbe;

/**
 * Spike gegen echte Kundenkonsolen: Welche Daten liefert die offizielle API, welche nur die inoffizielle?
 *
 *   php artisan unifi:probe --url=https://192.168.1.1            (lokal, Schlüssel wird abgefragt)
 *   php artisan unifi:probe --console-id=<ID aus dem Site Manager> (Cloud Connector, Site-Manager-Schlüssel)
 *   php artisan unifi:probe <uuid>                                 (gespeicherte Konsole)
 */
class UnifiProbeCommand extends Command
{
    protected $signature = 'unifi:probe
        {console? : UUID einer gespeicherten Konsole}
        {--url= : Lokale Adresse der Konsole, z. B. https://192.168.1.1}
        {--console-id= : Konsolen-ID für den Cloud Connector (api.ui.com)}
        {--network-path= : Pfad der Network-Anwendung (Standard /proxy/network, selbst gehostet: leer)}
        {--insecure : TLS-Zertifikat nicht prüfen (selbst signiert, nur lokal)}
        {--site= : Site-ID, interne Referenz oder Name (Standard: erste Site)}
        {--devices=3 : Anzahl Geräte für Detailabfragen}
        {--no-legacy : Inoffizielle Controller-API nicht prüfen}
        {--samples : Maskierte Beispielwerte in den Bericht aufnehmen}';

    protected $description = 'UniFi-Konsole abfragen und dokumentieren, welche Daten verfügbar sind (Spike)';

    public function handle(): int
    {
        $console = null;
        if ($id = $this->argument('console')) {
            $console = UnifiConsole::query()->findOrFail($id);
            $client = UnifiClient::forConsole($console);
        } else {
            if (! $this->option('url') && ! $this->option('console-id')) {
                $this->error('Entweder --url (lokal), --console-id (Cloud) oder eine gespeicherte Konsole angeben.');

                return self::INVALID;
            }
            // Schlüssel nicht als Parameter (stünde in der Prozessliste und im Verlauf)
            $key = (string) (env('UNIFI_PROBE_KEY') ?: $this->secret('API-Key'));
            if ($key === '') {
                $this->error('Kein API-Key angegeben.');

                return self::INVALID;
            }
            $networkPath = $this->option('network-path');
            $client = $this->option('console-id')
                ? UnifiClient::cloud((string) $this->option('console-id'), $key, $networkPath)
                : UnifiClient::local((string) $this->option('url'), $key, ! $this->option('insecure'), $networkPath);
        }

        $this->info('Frage ab: '.$client->networkBase());
        $report = (new UnifiProbe(
            $client,
            withSamples: (bool) $this->option('samples'),
            deviceDetails: max(0, (int) $this->option('devices')),
            legacy: ! $this->option('no-legacy'),
            onlySite: $this->option('site') ?: null,
        ))->run();
        $report['target'] = ['mode' => $this->option('console-id') || $console?->mode === UnifiConsole::MODE_CLOUD ? 'cloud' : 'local'];

        $this->table(['API', 'Pfad', 'Status', 'Anzahl', 'ms', 'Fehler'], collect($report['steps'])->map(fn ($s) => [
            $s['api'], $s['path'], $s['status'], $s['count'] ?? '', $s['duration_ms'], mb_strimwidth($s['error'] ?? '', 0, 60, '…'),
        ])->all());
        $this->table(['Frage', 'Offizielle API', 'Inoffizielle API'], collect($report['capabilities'])->map(fn ($c) => [
            $c['label'], $c['official'] ? 'ja' : 'nein', $c['legacy'] === null ? '–' : ($c['legacy'] ? 'ja' : 'nein'),
        ])->all());

        $path = config('unifi.probe_path').'/probe-'.now()->format('Ymd-His').'.json';
        Storage::disk(config('unifi.probe_disk'))->put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->info('Bericht: '.Storage::disk(config('unifi.probe_disk'))->path($path));

        $console?->forceFill(['last_probe_at' => now(), 'last_probe_summary' => [
            'application_version' => $report['application_version'],
            'capabilities' => collect($report['capabilities'])->mapWithKeys(fn ($c) => [$c['key'] => ['official' => $c['official'], 'legacy' => $c['legacy']]]),
        ]])->save();

        return self::SUCCESS;
    }
}
