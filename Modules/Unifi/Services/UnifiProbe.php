<?php

namespace Modules\Unifi\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Spike: Welche Daten liefert eine echte Konsole – über die offizielle API und über die inoffizielle
 * Controller-API? Der Bericht enthält standardmäßig nur Feldnamen, Anzahlen und Statuscodes, keine Werte
 * (Beispielwerte nur mit $withSamples, dann maskiert). So kann er gefahrlos geteilt werden.
 */
class UnifiProbe
{
    /** Fragen des Spikes: Fähigkeit → Muster für Feldpfade (offiziell bzw. inoffiziell) */
    public const CAPABILITIES = [
        'switch_ports' => ['Port-Liste je Switch', '/interfaces\.ports\[\]\./i', '/^port_table\[\]\./'],
        'port_state' => ['Port-Status und Geschwindigkeit', '/ports\[\]\.(state|speedMbps|maxSpeedMbps)/i', '/^port_table\[\]\.(up|speed)$/'],
        'port_poe' => ['PoE je Port', '/ports\[\]\.poe/i', '/^port_table\[\]\.poe_/'],
        'port_vlan' => ['VLAN bzw. Port-Profil je Port', '/ports\[\]\..*(vlan|network|profile)/i', '/^port_table\[\]\.(portconf_id|native_networkconf_id|tagged_vlan_mgmt|excluded_networkconf_ids)/'],
        'lldp' => ['LLDP-Nachbarn', '/(lldp|neighbo)/i', '/^lldp_table\[\]\./'],
        'client_port' => ['Clients mit Switch-Port', '/^clients:.*(uplink|port)/i', '/^clients:sw_port$/'],
        'uplink' => ['Uplink-Topologie', '/^devices?:.*uplink/i', '/^uplink\./'],
        'firmware' => ['Firmware-Stand', '/firmware/i', '/^version$/'],
        'networks' => ['Netze/VLANs (ID, Subnetz, DHCP)', '/^networks:/i', '/^networkconf:(vlan|ip_subnet)/'],
        'wlans' => ['WLANs (SSID, Sicherheit)', '/^wifi:/i', '/^wlanconf:(security|wpa_mode)/'],
    ];

    protected array $steps = [];

    public function __construct(
        protected UnifiClient $client,
        protected bool $withSamples = false,
        protected int $deviceDetails = 3,
        protected bool $legacy = true,
        protected ?string $onlySite = null,
    ) {}

    public function run(): array
    {
        $this->steps = [];
        $info = $this->step('integration', 'v1/info', fn () => $this->client->integration('v1/info'));
        $sites = $this->listStep('v1/sites', 'v1/sites');

        $officialFields = [];
        $legacyFields = [];
        foreach ($sites as $site) {
            $siteId = (string) ($site['id'] ?? '');
            $ref = (string) ($site['internalReference'] ?? 'default');
            if ($siteId === '' || ($this->onlySite && ! in_array($this->onlySite, [$siteId, $ref, $site['name'] ?? null], true))) {
                continue;
            }

            $devices = $this->listStep("v1/sites/{$siteId}/devices", 'v1/sites/{siteId}/devices', 'devices', $officialFields);
            // Switches zuerst: dort stehen Ports, VLANs und LLDP
            $sample = collect($devices)->sortByDesc(fn ($d) => (int) $this->looksLikeSwitch($d))->take($this->deviceDetails);
            foreach ($sample as $device) {
                $id = (string) ($device['id'] ?? '');
                $this->step('integration', 'v1/sites/{siteId}/devices/{deviceId}', fn () => $this->client->integration("v1/sites/{$siteId}/devices/{$id}"), 'device', $officialFields);
                $this->step('integration', 'v1/sites/{siteId}/devices/{deviceId}/statistics/latest', fn () => $this->client->integration("v1/sites/{$siteId}/devices/{$id}/statistics/latest"), 'statistics', $officialFields);
            }
            $this->listStep("v1/sites/{$siteId}/clients", 'v1/sites/{siteId}/clients', 'clients', $officialFields);
            // Endpunkte, deren Existenz geprüft wird (404 ist ein gültiges Ergebnis)
            $this->listStep("v1/sites/{$siteId}/networks", 'v1/sites/{siteId}/networks', 'networks', $officialFields);
            $this->listStep("v1/sites/{$siteId}/wifi/broadcasts", 'v1/sites/{siteId}/wifi/broadcasts', 'wifi', $officialFields);

            if ($this->legacy) {
                foreach ([
                    ['stat/device', 'device'], ['stat/sta', 'clients'], ['rest/networkconf', 'networkconf'],
                    ['rest/portconf', 'portconf'], ['rest/wlanconf', 'wlanconf'],
                ] as [$path, $prefix]) {
                    $this->step('legacy', "s/{site}/{$path}", fn () => $this->client->legacy("s/{$ref}/{$path}"), $prefix, $legacyFields, legacy: true);
                }
            }
            break; // eine Site reicht für den Spike (mit --site gezielt wählbar)
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'portflow_version' => config('portflow.version'),
            'application_version' => $info['applicationVersion'] ?? null,
            'sites' => count($sites),
            'steps' => $this->steps,
            'capabilities' => $this->evaluate($officialFields, $legacyFields),
        ];
    }

    /** @return list<array> */
    protected function listStep(string $path, string $label, string $prefix = 'list', array &$fields = []): array
    {
        $started = microtime(true);
        try {
            $result = $this->client->integrationList($path);
        } catch (UnifiConnectionException $e) {
            $this->steps[] = ['api' => 'integration', 'path' => $label, 'status' => 0, 'error' => $e->getMessage(), 'duration_ms' => $this->ms($started)];

            return [];
        }
        $paths = $this->collectPaths($result['items']);
        $this->addFields($fields, $prefix, $paths);
        $this->steps[] = array_filter([
            'api' => 'integration',
            'path' => $label,
            'status' => $result['status'],
            'count' => count($result['items']),
            'total' => $result['total'],
            'error' => $result['error'],
            'duration_ms' => $this->ms($started),
            'fields' => $paths,
            'sample' => $this->withSamples && $result['items'] ? $this->mask($result['items'][0]) : null,
        ], fn ($v) => $v !== null);

        return $result['items'];
    }

    protected function step(string $api, string $label, callable $call, string $prefix = 'info', array &$fields = [], bool $legacy = false): array
    {
        $started = microtime(true);
        try {
            /** @var Response $response */
            $response = $call();
        } catch (UnifiConnectionException $e) {
            $this->steps[] = ['api' => $api, 'path' => $label, 'status' => 0, 'error' => $e->getMessage(), 'duration_ms' => $this->ms($started)];

            return [];
        }
        $body = $response->json() ?? [];
        // Controller-API: {"meta":{"rc":"ok"},"data":[…]}; offizielle API: Objekt oder {"data":[…]}
        $payload = $legacy || (is_array($body) && array_key_exists('data', $body) && array_is_list($body['data'] ?? null))
            ? ($body['data'] ?? [])
            : $body;
        $items = array_is_list($payload) ? $payload : [$payload];
        $paths = $response->successful() ? $this->collectPaths($items) : [];
        $this->addFields($fields, $prefix, $paths);

        $this->steps[] = array_filter([
            'api' => $api,
            'path' => $label,
            'status' => $response->status(),
            'count' => $response->successful() ? count($items) : null,
            'error' => $response->failed() ? UnifiClient::errorOf($response) : null,
            'duration_ms' => $this->ms($started),
            'fields' => $paths ?: null,
            'sample' => $this->withSamples && $response->successful() && $items ? $this->mask($items[0]) : null,
        ], fn ($v) => $v !== null);

        return $response->successful() && is_array($payload) && ! array_is_list($payload) ? $payload : [];
    }

    /** Feldpfade aller Einträge, Listen als „[]“, z. B. interfaces.ports[].speedMbps */
    public function collectPaths(array $items): array
    {
        $paths = [];
        $walk = function ($value, string $prefix) use (&$walk, &$paths) {
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                foreach ($value as $key => $child) {
                    $walk($child, $prefix === '' ? (string) $key : "{$prefix}.{$key}");
                }
            } elseif (is_array($value) && $value !== []) {
                foreach (array_slice($value, 0, 50) as $child) {
                    $walk($child, "{$prefix}[]");
                }
            } elseif ($prefix !== '') {
                $paths[$prefix] = true;
            }
        };
        foreach ($items as $item) {
            $walk($item, '');
        }
        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    protected function addFields(array &$fields, string $prefix, array $paths): void
    {
        foreach ($paths as $path) {
            $fields[] = "{$prefix}:{$path}";
            $fields[] = $path; // ohne Präfix für Muster wie interfaces.ports[]
        }
    }

    protected function evaluate(array $official, array $legacy): array
    {
        $result = [];
        foreach (self::CAPABILITIES as $key => [$label, $officialPattern, $legacyPattern]) {
            $o = array_values(array_unique(preg_grep($officialPattern, $official) ?: []));
            $l = $this->legacy ? array_values(array_unique(preg_grep($legacyPattern, $legacy) ?: [])) : [];
            $result[] = [
                'key' => $key,
                'label' => __($label),
                'official' => $o !== [],
                'legacy' => $this->legacy ? $l !== [] : null,
                'evidence' => array_slice(array_merge($o, $l), 0, 6),
            ];
        }

        return $result;
    }

    protected function looksLikeSwitch(array $device): bool
    {
        $text = mb_strtolower(json_encode(Arr::only($device, ['model', 'features', 'type', 'name'])) ?: '');

        return str_contains($text, 'switching') || str_contains($text, 'usw') || str_contains($text, 'switch');
    }

    /** Beispielwerte maskieren: MAC, IP, Namen, Seriennummern */
    public function mask(mixed $value, string $key = ''): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->mask($v, (string) $k);
            }

            return $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match('/(name|host|serial|email|ssid|password|passphrase|key|secret|note)/i', $key)) {
            return '***';
        }
        if (preg_match('/^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/i', $value)) {
            return substr($value, 0, 8).':xx:xx:xx';
        }
        if (filter_var($value, FILTER_VALIDATE_IP)) {
            return Str::contains($value, ':') ? 'xxxx::x' : preg_replace('/\.\d+\.\d+$/', '.x.x', $value);
        }

        return $value;
    }

    protected function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
