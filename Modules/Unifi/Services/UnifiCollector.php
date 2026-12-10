<?php

namespace Modules\Unifi\Services;

use Illuminate\Http\Client\Response;

/**
 * Holt die Daten einer UniFi-Site und liefert ein Snapshot (siehe UnifiMapper).
 * Bevorzugt die Controller-API (Ports mit VLANs, LLDP, Clients am Port); ist sie nicht nutzbar,
 * reicht die offizielle API für Geräte, Ports und Status.
 */
class UnifiCollector
{
    public function __construct(protected UnifiClient $client, protected int $maxDetails = 300) {}

    /**
     * @return array{api: string, site: array, devices: list<array>, clients: list<array>, networks: list<array>, wlans: ?list<array>, warnings: list<string>}
     *
     * @throws UnifiConnectionException
     * @throws UnifiSyncException
     */
    public function collect(?string $site = null): array
    {
        $resolved = $this->resolveSite($site);
        $ref = $resolved['internalReference'] ?? 'default';
        $warnings = [];

        $devices = $this->legacy("s/{$ref}/stat/device");
        if ($devices !== null) {
            $networks = UnifiMapper::legacyNetworks($this->legacy("s/{$ref}/rest/networkconf") ?? $this->warn($warnings, __('Netze (networkconf) nicht lesbar')));
            $portconf = $this->legacy("s/{$ref}/rest/portconf") ?? $this->warn($warnings, __('Port-Profile (portconf) nicht lesbar, VLANs nur aus Port-Overrides'));
            $clients = $this->legacy("s/{$ref}/stat/sta") ?? $this->warn($warnings, __('Clients (stat/sta) nicht lesbar'));
            $wlanconf = $this->legacy("s/{$ref}/rest/wlanconf");
            if ($wlanconf === null) {
                $warnings[] = __('WLANs (wlanconf) nicht lesbar');
            }

            return [
                'api' => 'legacy',
                'site' => $resolved,
                'devices' => UnifiMapper::legacyDevices($devices, $networks, $portconf),
                'clients' => UnifiMapper::legacyClients($clients),
                'networks' => $networks,
                'wlans' => $wlanconf === null ? null : UnifiMapper::legacyWlans($wlanconf, $networks),
                'warnings' => $warnings,
            ];
        }

        // Offizielle API: Geräteliste + Details je Gerät (Ports), keine VLANs/LLDP/Client-Ports
        $warnings[] = __('Controller-API nicht verfügbar: nur Geräte, Ports und Status (keine VLANs, LLDP, Clients am Port).');
        $siteId = (string) $resolved['id'];
        $list = $this->client->integrationList("v1/sites/{$siteId}/devices");
        if ($list['error']) {
            throw new UnifiSyncException(__('Geräte nicht lesbar: :error', ['error' => $list['error']]));
        }
        $details = [];
        foreach (array_slice($list['items'], 0, $this->maxDetails) as $device) {
            $id = (string) ($device['id'] ?? '');
            $response = $id !== '' ? $this->client->integration("v1/sites/{$siteId}/devices/{$id}") : null;
            if ($response?->successful()) {
                $details[$id] = $response->json() ?? [];
            }
        }
        if (count($list['items']) > $this->maxDetails) {
            $warnings[] = __('Nur :max von :count Geräten mit Port-Details.', ['max' => $this->maxDetails, 'count' => count($list['items'])]);
        }
        $networks = $this->client->integrationList("v1/sites/{$siteId}/networks");

        return [
            'api' => 'official',
            'site' => $resolved,
            'devices' => UnifiMapper::officialDevices($list['items'], $details),
            'clients' => [],
            'networks' => $networks['error'] ? [] : UnifiMapper::officialNetworks($networks['items']),
            'wlans' => null, // nur über die Controller-API
            'warnings' => $warnings,
        ];
    }

    /** Site über ID, interne Referenz oder Namen; ohne Angabe die einzige bzw. „default“ */
    public function resolveSite(?string $wanted): array
    {
        $sites = $this->client->integrationList('v1/sites');
        if ($sites['error']) {
            throw new UnifiSyncException(__('Sites nicht lesbar: :error', ['error' => $sites['error']]));
        }
        $items = collect($sites['items']);
        $site = $wanted
            ? $items->first(fn ($s) => in_array(mb_strtolower($wanted), array_map(fn ($v) => mb_strtolower((string) $v), [$s['id'] ?? '', $s['internalReference'] ?? '', $s['name'] ?? '']), true))
            : ($items->count() === 1 ? $items->first() : $items->firstWhere('internalReference', 'default'));
        if (! $site) {
            throw new UnifiSyncException($wanted
                ? __('UniFi-Site „:site“ nicht gefunden (vorhanden: :sites).', ['site' => $wanted, 'sites' => $items->pluck('name')->implode(', ')])
                : __('Mehrere UniFi-Sites vorhanden, bitte an der Konsole die Site angeben: :sites', ['sites' => $items->pluck('name')->implode(', ')]));
        }

        return ['id' => $site['id'] ?? null, 'internalReference' => $site['internalReference'] ?? 'default', 'name' => $site['name'] ?? null];
    }

    /** Daten der Controller-API oder null, wenn der Endpunkt nicht nutzbar ist */
    protected function legacy(string $path): ?array
    {
        /** @var Response $response */
        $response = $this->client->legacy($path);
        $data = $response->successful() ? $response->json('data') : null;

        return is_array($data) ? $data : null;
    }

    protected function warn(array &$warnings, string $message): array
    {
        $warnings[] = $message;

        return [];
    }
}
