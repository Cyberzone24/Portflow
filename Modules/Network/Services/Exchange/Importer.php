<?php

namespace Modules\Network\Services\Exchange;

use App\Support\Mac;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Http\Controllers\AddressingController;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\CustomFields;
use Modules\Network\Services\DryRunRollback;
use Modules\Network\Support\PortNames;

/**
 * Import der Netzwerkdoku eines Kunden. Alles oder nichts: Ein Fehler in einer Zeile verwirft den ganzen
 * Import; die Vorschau rechnet denselben Lauf und rollt ihn zurück.
 *
 * Regeln:
 * - Zeilen werden über „id“ oder den sprechenden Schlüssel gefunden, sonst angelegt. Gelöscht wird nie.
 * - Nur vorhandene Spalten werden übernommen; eine leere Zelle leert das Feld (Pflichtfelder bleiben).
 * - Verweise (Standort, Ort, Gerät, Port, VLAN) müssen existieren, auch weiter oben in derselben Datei.
 */
class Importer
{
    public const MAX_ROWS = 20000;

    /** Zeilen in der Antwort (Fehler zuerst) */
    public const MAX_REPORTED = 1000;

    private const BOOLEAN_TRUE = ['1', 'ja', 'j', 'yes', 'y', 'true', 'wahr', 'x'];

    private const BOOLEAN_FALSE = ['0', 'nein', 'n', 'no', 'false', 'falsch', '-'];

    private array $results = [];

    /** Eigene Felder der aktuellen Zeile: [Objektart, Werte] */
    private ?array $pendingCustom = null;

    /** Bereich → Modell-ID → Zeile (doppelte Zeilen in einer Datei erkennen) */
    private array $touched = [];

    private array $summary = [];

    private array $sites = [];

    private ?string $primarySite = null;

    /** "siteId|pfad" → Location */
    private array $locations = [];

    /** id → Pfad */
    private array $paths = [];

    /** name → [Device] */
    private array $devices = [];

    /** id → Device */
    private array $devicesById = [];

    /** deviceId → matchKey → DevicePort */
    private array $ports = [];

    public function __construct(private Customer $customer, private string $source = 'import') {}

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $sections  Bereich → Zeilennummer → Spalten
     */
    public function run(array $sections, bool $apply): array
    {
        $applied = false;
        $total = array_sum(array_map('count', $sections));
        if ($total > self::MAX_ROWS) {
            throw new InvalidArgumentException(__('Zu viele Zeilen (höchstens :max).', ['max' => self::MAX_ROWS]));
        }
        foreach (array_keys($sections) as $entity) {
            if (! isset(Schema::ENTITIES[$entity])) {
                throw new InvalidArgumentException(__('Unbekannter Bereich „:entity“.', ['entity' => $entity]));
            }
        }

        try {
            DB::transaction(function () use ($sections, $apply) {
                $this->load();
                foreach (array_keys(Schema::ENTITIES) as $entity) {
                    if (! isset($sections[$entity])) {
                        continue;
                    }
                    $this->summary[$entity] = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0];
                    $unknown = collect($sections[$entity])->flatMap(fn ($row) => array_keys($row))->unique()
                        ->diff(Schema::columns($entity, $this->customer->id))->values();
                    if ($unknown->isNotEmpty()) {
                        $this->result($entity, 1, 'error', null, [], [__('Unbekannte Spalten: :columns', ['columns' => $unknown->implode(', ')])]);

                        continue;
                    }
                    foreach ($sections[$entity] as $line => $row) {
                        $this->row($entity, (int) $line, $row);
                    }
                }
                if (! $apply || $this->errorCount() > 0) {
                    throw new DryRunRollback;
                }
                JournalEntry::record($this->customer, $this->customer->id, $this->source, 'import',
                    __('Import: :summary', ['summary' => $this->describe()]), ['summary' => $this->summary]);
            });
            $applied = true;
        } catch (DryRunRollback) {
            // Vorschau oder Fehler: nichts gespeichert
        }

        $rows = collect($this->results)->sortBy(fn ($r) => [$r['action'] === 'error' ? 0 : 1])->values();

        return [
            'applied' => $applied,
            'errors' => $this->errorCount(),
            'summary' => $this->summary,
            'rows' => $rows->take(self::MAX_REPORTED)->all(),
            'rows_truncated' => $rows->count() > self::MAX_REPORTED,
        ];
    }

    private function row(string $entity, int $line, array $row): void
    {
        try {
            $this->pendingCustom = $this->customValues($entity, $row);
            $row = array_filter($row, fn ($k) => ! str_starts_with((string) $k, Schema::CUSTOM_PREFIX), ARRAY_FILTER_USE_KEY);
            [$model, $label, $changes] = match ($entity) {
                'locations' => $this->location($row),
                'vlans' => $this->vlan($row),
                'ip_ranges' => $this->ipRange($row),
                'wlans' => $this->wlan($row),
                'devices' => $this->device($row),
                'ports' => $this->port($row),
                'connections' => $this->connection($row),
            };
            if (isset($this->touched[$entity][$model->getKey()])) {
                throw new InvalidArgumentException(__('Doppelt in der Datei (wie Zeile :row).', ['row' => $this->touched[$entity][$model->getKey()]]));
            }
            $this->touched[$entity][$model->getKey()] = $line;
            $action = $model->wasRecentlyCreated ? 'created' : ($changes ? 'updated' : 'unchanged');
            $this->result($entity, $line, $action, $label, $model->wasRecentlyCreated ? [] : $changes);
        } catch (ValidationException $e) {
            $this->result($entity, $line, 'error', $this->guessLabel($entity, $row), [], collect($e->errors())->flatten()->all());
        } catch (InvalidArgumentException $e) {
            $this->result($entity, $line, 'error', $this->guessLabel($entity, $row), [], [$e->getMessage()]);
        }
    }

    // ── Bereiche ──────────────────────────────────────────────────────────────

    private function location(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'site' => ['nullable', 'string', 'max:255'],
            'path' => ['required', 'string', 'max:1000'],
            'type' => ['required', Rule::in(array_keys(Location::TYPES))],
            'status' => ['nullable', Rule::in(array_keys(config('network.statuses')))],
            'rack_units' => ['nullable', 'integer', 'min:1', 'max:60'],
            'max_load_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'floor_area_m2' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'width_cm' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'depth_cm' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'pos_x_cm' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            'pos_y_cm' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            'rotation' => ['nullable', 'integer', 'min:0', 'max:359'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $siteId = $this->siteFor($data, required: true);
        $segments = $this->segments($data['path']);
        $name = array_pop($segments);
        $parent = null;
        if ($segments) {
            $parent = $this->locations[$siteId.'|'.$this->key(implode(' / ', $segments))]
                ?? throw new InvalidArgumentException(__('Übergeordneter Ort „:path“ fehlt (weiter oben in der Datei anlegen).', ['path' => implode(' / ', $segments)]));
        }
        if (! in_array($parent?->type, Location::ALLOWED_PARENTS[$data['type']], true)) {
            throw new InvalidArgumentException(__(':type kann nicht unter :parent liegen.', ['type' => __(Location::TYPES[$data['type']]), 'parent' => $parent ? __(Location::TYPES[$parent->type]) : __('dem Standort')]));
        }

        $location = $this->byId(Location::class, $data['id'] ?? null)
            ?? $this->locations[$siteId.'|'.$this->key(implode(' / ', [...$segments, $name]))]
            ?? new Location(['customer_id' => $this->customer->id]);
        if ($location->exists && $parent && in_array($location->id, $this->ancestorIds($parent), true)) {
            throw new InvalidArgumentException(__('Ein Ort kann nicht unter sich selbst liegen.'));
        }
        $location->fill(['site_id' => $siteId, 'parent_id' => $parent?->id, 'name' => $name, 'type' => $data['type']]);
        $location->fill($this->present($data, ['status', 'rack_units', 'max_load_kg', 'floor_area_m2', 'width_cm', 'depth_cm', 'pos_x_cm', 'pos_y_cm', 'rotation', 'description'], required: ['status']));
        $changes = $this->save($location);
        if ($location->wasRecentlyCreated || array_intersect($changes, ['name', 'parent_id', 'site_id'])) {
            $this->indexLocations();
        }

        return [$location, $this->paths[$location->id], $changes];
    }

    private function vlan(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'site' => ['nullable', 'string', 'max:255'],
            'vid' => ['required', 'integer', 'between:1,4094'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $siteId = $this->siteFor($data);
        $existing = Vlan::query()->where('customer_id', $this->customer->id)->where('site_id', $siteId)->where('vid', $data['vid'])->first();
        $vlan = $this->byId(Vlan::class, $data['id'] ?? null) ?? $existing ?? new Vlan(['customer_id' => $this->customer->id, 'source' => $this->source]);
        if ($existing && ! $existing->is($vlan)) {
            throw new InvalidArgumentException(__('VLAN :vid gibt es am Standort schon.', ['vid' => $data['vid']]));
        }
        $vlan->fill(['site_id' => $siteId, 'vid' => (int) $data['vid'], 'name' => $data['name']] + $this->present($data, ['description', 'color']));

        return [$vlan, "VLAN {$data['vid']}", $this->save($vlan)];
    }

    private function ipRange(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'site' => ['nullable', 'string', 'max:255'],
            'vlan' => ['nullable', 'integer', 'between:1,4094'],
            'name' => ['nullable', 'string', 'max:255'],
            'cidr' => ['required', 'string', 'max:49', fn ($a, $v, $fail) => AddressingController::validCidr($v) ? null : $fail(__('Ungültiges Netz (z. B. 192.168.10.0/24).'))],
            'gateway' => ['nullable', 'ip'],
            'dns_servers' => ['nullable', 'string', 'max:255'],
            'dns_zone' => ['nullable', 'string', 'max:255'],
            'dhcp_server' => ['nullable', 'ip'],
            'dhcp_start' => ['nullable', 'ip'],
            'dhcp_end' => ['nullable', 'ip'],
        ]);
        [$ip, $bits] = explode('/', $data['cidr']);
        $cidr = inet_ntop(inet_pton($ip)).'/'.(int) $bits;
        $siteId = $this->siteFor($data);
        $range = $this->byId(IpRange::class, $data['id'] ?? null)
            ?? IpRange::query()->where('customer_id', $this->customer->id)->where('cidr', $cidr)->first()
            ?? new IpRange(['customer_id' => $this->customer->id, 'source' => $this->source]);
        $range->fill(['cidr' => $cidr, 'site_id' => $siteId]);
        if (array_key_exists('vlan', $data)) {
            $range->vlan_id = $this->vlanId($data['vlan'], $siteId);
        }
        $range->fill($this->present($data, ['name', 'gateway', 'dns_servers', 'dns_zone', 'dhcp_server', 'dhcp_start', 'dhcp_end']));

        return [$range, $cidr, $this->save($range)];
    }

    private function wlan(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'site' => ['nullable', 'string', 'max:255'],
            'vlan' => ['nullable', 'integer', 'between:1,4094'],
            'ssid' => ['required', 'string', 'max:32'],
            'security' => ['nullable', Rule::in(array_keys(Wlan::SECURITY))],
            'protocol' => ['nullable', Rule::in(array_keys(Wlan::PROTOCOLS))],
            'encryption' => ['nullable', Rule::in(['ccmp', 'tkip', 'auto'])],
            'is_guest' => ['nullable', 'boolean'],
            'client_isolation' => ['nullable', 'boolean'],
            'hidden' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
        ], booleans: ['is_guest', 'client_isolation', 'hidden', 'enabled']);
        $siteId = $this->siteFor($data);
        $wlan = $this->byId(Wlan::class, $data['id'] ?? null)
            ?? Wlan::query()->where('customer_id', $this->customer->id)->where('site_id', $siteId)->where('ssid', $data['ssid'])->first()
            ?? new Wlan(['customer_id' => $this->customer->id, 'source' => $this->source]);
        $wlan->fill(['ssid' => $data['ssid'], 'site_id' => $siteId]);
        if (array_key_exists('vlan', $data)) {
            $wlan->vlan_id = $this->vlanId($data['vlan'], $siteId);
        }
        $wlan->fill($this->present($data, ['security', 'protocol', 'encryption', 'is_guest', 'client_isolation', 'hidden', 'enabled', 'description'],
            required: ['security', 'is_guest', 'hidden', 'enabled']));
        if (in_array($wlan->security, ['open', 'wep'], true)) {
            $wlan->protocol = $wlan->encryption = null;
        }

        return [$wlan, $data['ssid'], $this->save($wlan)];
    }

    private function device(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'site' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:1000'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(array_keys(config('network.device_types')))],
            'status' => ['nullable', Rule::in(array_keys(config('network.statuses')))],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'serial' => ['nullable', 'string', 'max:255'],
            'asset_tag' => ['nullable', 'string', 'max:255'],
            'mac_address' => ['nullable', 'string', 'max:20', fn ($a, $v, $fail) => $v && ! Mac::normalize($v) ? $fail(__('Ungültige MAC-Adresse.')) : null],
            'mgmt_ip' => ['nullable', 'ip'],
            'firmware' => ['nullable', 'string', 'max:255'],
            'rack_position' => ['nullable', 'integer', 'min:1', 'max:60'],
            'rack_units' => ['nullable', 'integer', 'min:1', 'max:60'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'power_w' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'phase' => ['nullable', Rule::in(Device::PHASES)],
            'stack_group' => ['nullable', 'string', 'max:100'],
            'stack_unit' => ['nullable', 'integer', 'min:1', 'max:16'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $device = $this->byId(Device::class, $data['id'] ?? null) ?? $this->deviceByName($data['name'], allowMissing: true)
            ?? new Device(['customer_id' => $this->customer->id, 'source' => $this->source]);
        if (! $device->exists || $device->name !== $data['name']) {
            $clash = $this->devices[$this->key($data['name'])] ?? [];
            if (array_filter($clash, fn (Device $d) => ! $d->is($device))) {
                throw new InvalidArgumentException(__('Ein Gerät „:name“ gibt es schon.', ['name' => $data['name']]));
            }
        }
        $device->fill(['name' => $data['name'], 'type' => $data['type']]);
        if (array_key_exists('location', $data)) {
            $location = $data['location'] ? $this->locationByPath($data['location'], $data['site'] ?? null) : null;
            $device->location_id = $location?->id;
            $device->site_id = $location?->site_id ?? $this->siteFor($data);
        } elseif (array_key_exists('site', $data) && ! $device->location_id) {
            $device->site_id = $this->siteFor($data);
        }
        $fields = $this->present($data, ['status', 'manufacturer', 'model', 'serial', 'asset_tag', 'mac_address', 'mgmt_ip', 'firmware',
            'rack_position', 'rack_units', 'weight_kg', 'power_w', 'phase', 'stack_group', 'stack_unit', 'description'], required: ['status']);
        if (array_key_exists('mac_address', $fields)) {
            $fields['mac_address'] = Mac::normalize($fields['mac_address']);
        }
        $device->fill($fields);
        $old = $device->exists ? $device->getOriginal('name') : null;
        $changes = $this->save($device);
        if ($old !== $device->name) {
            if ($old !== null) {
                $this->devices[$this->key($old)] = array_values(array_filter($this->devices[$this->key($old)] ?? [], fn ($d) => ! $d->is($device)));
            }
            $this->devices[$this->key($device->name)][] = $device;
        }
        $this->devicesById[$device->id] = $device;

        return [$device, $device->name, $changes];
    }

    private function port(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'device' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:100'],
            'sort' => ['nullable', 'integer', 'min:0'],
            'type' => ['nullable', Rule::in(array_keys(config('network.port_types')))],
            'status' => ['nullable', Rule::in(array_keys(config('network.statuses')))],
            'poe' => ['nullable', 'boolean'],
            'coupling' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'expected_vlans' => ['nullable', 'string', 'max:20000'],
            'expected_speed' => ['nullable', 'integer', 'min:1', 'max:800000'],
            'expected_ip' => ['nullable', 'ip'],
            'expected_hostname' => ['nullable', 'string', 'max:255'],
            'expected_dhcp' => ['nullable', 'boolean'],
        ], booleans: ['poe', 'coupling', 'expected_dhcp']);
        $vlans = array_key_exists('expected_vlans', $data) ? VlanList::parse($data['expected_vlans']) : null;

        // Mit id steht das Gerät fest (auch bei gleichnamigen Geräten)
        $port = $this->byId(DevicePort::class, $data['id'] ?? null);
        if ($port) {
            $device = $this->devicesById[$port->device_id];
            if ($this->key($device->name) !== $this->key($data['device'])) {
                throw new InvalidArgumentException(__('Der Port gehört zu :name, nicht zu :device.', ['name' => $device->name, 'device' => $data['device']]));
            }
        } else {
            $device = $this->deviceByName($data['device']);
            $port = $this->ports[$device->id][PortNames::matchKey($data['name'])] ?? null;
        }
        $clash = $this->ports[$device->id][PortNames::matchKey($data['name'])] ?? null;
        if ($port && $clash && ! $clash->is($port)) {
            throw new InvalidArgumentException(__('Den Port „:name“ gibt es an :name2 schon.', ['name' => $data['name'], 'name2' => $device->name]));
        }
        $port ??= new DevicePort([
            'device_id' => $device->id,
            'sort' => collect($this->ports[$device->id] ?? [])->max('sort') + 1,
        ]);
        $oldKey = $port->exists ? PortNames::matchKey($port->name) : null;
        $port->fill(['name' => $data['name']]);
        $port->fill($this->present($data, ['sort', 'type', 'status', 'poe', 'coupling', 'description', 'expected_speed', 'expected_ip', 'expected_hostname', 'expected_dhcp'],
            required: ['sort', 'type', 'status', 'poe', 'coupling']));
        $changes = $this->save($port);

        if ($vlans !== null) {
            $current = $port->vlans()->where('is_expected', true)->orderBy('vlan')->get()->map(fn ($v) => ['vlan' => $v->vlan, 'tagged' => (bool) $v->tagged])->all();
            $wanted = collect($vlans)->sortBy('vlan')->values()->all();
            if ($current !== $wanted) {
                $port->vlans()->where('is_expected', true)->delete();
                foreach ($wanted as $v) {
                    $port->vlans()->create($v + ['is_expected' => true]);
                }
                $changes[] = 'expected_vlans';
            }
        }
        if ($oldKey) {
            unset($this->ports[$device->id][$oldKey]);
        }
        $this->ports[$device->id][PortNames::matchKey($port->name)] = $port;

        return [$port, "{$device->name} · {$port->name}", $changes];
    }

    private function connection(array $row): array
    {
        $data = $this->validate($row, [
            'id' => ['nullable', 'uuid'],
            'a_device' => ['nullable', 'string'], 'a_port' => ['nullable', 'string'],
            'b_device' => ['nullable', 'string'], 'b_port' => ['nullable', 'string'],
            'expected_a_device' => ['nullable', 'string'], 'expected_a_port' => ['nullable', 'string'],
            'expected_b_device' => ['nullable', 'string'], 'expected_b_port' => ['nullable', 'string'],
            'cable_name' => ['nullable', 'string', 'max:255'],
            'cable_type' => ['nullable', 'string', 'max:50'],
            'length_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'crossover' => ['nullable', 'boolean'],
            'speed' => ['nullable', 'integer', 'min:1'],
            'group' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(array_keys(config('network.statuses')))],
            'description' => ['nullable', 'string', 'max:5000'],
        ], booleans: ['crossover']);

        // Mit id lösen die bisherigen Ports gleichnamige Geräte auf
        $known = $this->byId(Connection::class, $data['id'] ?? null);
        $prefer = $known ? array_filter([$known->port_a_id, $known->port_b_id, $known->expected_port_a_id, $known->expected_port_b_id]) : [];
        $a = $this->endpoint($data, 'a_device', 'a_port', $prefer);
        $b = $this->endpoint($data, 'b_device', 'b_port', $prefer);
        $ea = $this->endpoint($data, 'expected_a_device', 'expected_a_port', $prefer);
        $eb = $this->endpoint($data, 'expected_b_device', 'expected_b_port', $prefer);
        $actual = array_filter([$a, $b]);
        $expected = array_filter([$ea, $eb]);
        if (count($actual) === 1 || count($expected) === 1 || (! $actual && ! $expected)) {
            throw new InvalidArgumentException(__('Eine Verbindung braucht zwei Enden (Ist und/oder Soll).'));
        }
        if (($a && $b && $a->is($b)) || ($ea && $eb && $ea->is($eb))) {
            throw new InvalidArgumentException(__('Ein Port kann nicht mit sich selbst verbunden werden.'));
        }

        $connection = $known
            ?? ($actual ? $this->connectionBetween('port', $a, $b) : null)
            ?? ($expected ? $this->connectionBetween('expected_port', $ea, $eb) : null)
            ?? new Connection(['customer_id' => $this->customer->id, 'source' => $this->source]);

        // Ist-Enden an Endgeräten und Switches dürfen nur ein Kabel haben (Durchreichen haben zwei Seiten)
        foreach ($actual as $port) {
            if ($port->device->isPassthrough()) {
                continue;
            }
            $other = Connection::query()->where('customer_id', $this->customer->id)
                ->where(fn ($q) => $q->where('port_a_id', $port->id)->orWhere('port_b_id', $port->id))
                ->when($connection->exists, fn ($q) => $q->whereKeyNot($connection->id))->first();
            if ($other) {
                throw new InvalidArgumentException(__(':name · :name2 ist schon verbunden. Bestehende Verbindung erst entfernen.', ['name' => $port->device->name, 'name2' => $port->name]));
            }
        }

        $connection->fill(['port_a_id' => $a?->id, 'port_b_id' => $b?->id, 'expected_port_a_id' => $ea?->id, 'expected_port_b_id' => $eb?->id]);
        $connection->fill($this->present($data, ['cable_name', 'cable_type', 'length_m', 'crossover', 'speed', 'group', 'status', 'description'],
            required: ['crossover', 'status']));
        $ends = $actual ?: $expected;
        $label = collect($ends)->map(fn ($p) => "{$p->device->name} · {$p->name}")->implode(' ↔ ');

        return [$connection, $label, $this->save($connection)];
    }

    // ── Hilfen ────────────────────────────────────────────────────────────────

    private function load(): void
    {
        foreach (Site::query()->where('customer_id', $this->customer->id)->orderByDesc('is_primary')->get() as $site) {
            $this->sites[$this->key($site->name)] ??= $site->id;
            $this->primarySite ??= $site->id;
        }
        $this->indexLocations();
        foreach (Device::query()->where('customer_id', $this->customer->id)->get() as $device) {
            $this->devices[$this->key($device->name)][] = $device;
            $this->devicesById[$device->id] = $device;
        }
        $ids = collect($this->devices)->flatten()->pluck('id');
        foreach (DevicePort::query()->whereIn('device_id', $ids)->get() as $port) {
            $this->ports[$port->device_id][PortNames::matchKey($port->name)] = $port;
        }
    }

    private function indexLocations(): void
    {
        $all = Location::query()->where('customer_id', $this->customer->id)->get()->keyBy('id');
        $this->locations = $this->paths = [];
        foreach ($all as $location) {
            $names = [];
            for ($l = $location, $guard = 0; $l && $guard < 32; $l = $all[$l->parent_id] ?? null, $guard++) {
                array_unshift($names, $l->name);
            }
            $this->paths[$location->id] = implode(' / ', $names);
            $this->locations[$location->site_id.'|'.$this->key($this->paths[$location->id])] = $location;
        }
    }

    private function ancestorIds(Location $location): array
    {
        $ids = [];
        for ($l = $location, $guard = 0; $l && $guard < 32; $l = $l->parent_id ? Location::find($l->parent_id) : null, $guard++) {
            $ids[] = $l->id;
        }

        return $ids;
    }

    private function locationByPath(string $path, ?string $site): Location
    {
        $key = $this->key(implode(' / ', $this->segments($path)));
        if ($site) {
            return $this->locations[$this->siteFor(['site' => $site]).'|'.$key] ?? throw new InvalidArgumentException(__('Ort „:path“ gibt es am Standort nicht.', ['path' => $path]));
        }
        $hits = array_values(array_filter($this->locations, fn ($l, $k) => str_ends_with($k, '|'.$key), ARRAY_FILTER_USE_BOTH));

        return match (count($hits)) {
            1 => $hits[0],
            0 => throw new InvalidArgumentException(__('Ort „:path“ gibt es nicht.', ['path' => $path])),
            default => throw new InvalidArgumentException(__('Ort „:path“ gibt es an mehreren Standorten; Spalte site angeben.', ['path' => $path])),
        };
    }

    private function deviceByName(string $name, bool $allowMissing = false): ?Device
    {
        $hits = $this->devices[$this->key($name)] ?? [];

        return match (count($hits)) {
            1 => $hits[0],
            0 => $allowMissing ? null : throw new InvalidArgumentException(__('Gerät „:name“ gibt es nicht.', ['name' => $name])),
            default => throw new InvalidArgumentException(__('Gerät „:name“ ist nicht eindeutig; Spalte id verwenden.', ['name' => $name])),
        };
    }

    private function endpoint(array $data, string $deviceField, string $portField, array $prefer = []): ?DevicePort
    {
        $device = $data[$deviceField] ?? null;
        $port = $data[$portField] ?? null;
        if (! $device && ! $port) {
            return null;
        }
        if (! $device || ! $port) {
            throw new InvalidArgumentException(__(':device_field und :port_field gehören zusammen.', ['device_field' => $deviceField, 'port_field' => $portField]));
        }
        // Gleichnamige Geräte: den Port nehmen, den die Verbindung schon hat
        $candidates = $this->devices[$this->key($device)] ?? [];
        if (count($candidates) > 1 && $prefer) {
            foreach ($candidates as $d) {
                $p = $this->ports[$d->id][PortNames::matchKey($port)] ?? null;
                if ($p && in_array($p->id, $prefer, true)) {
                    return $p->setRelation('device', $d);
                }
            }
        }
        $d = $this->deviceByName($device);
        $p = $this->ports[$d->id][PortNames::matchKey($port)] ?? throw new InvalidArgumentException(__('Port „:port“ an :name gibt es nicht (erst im Bereich Ports anlegen).', ['port' => $port, 'name' => $d->name]));

        return $p->setRelation('device', $d);
    }

    private function connectionBetween(string $prefix, DevicePort $x, DevicePort $y): ?Connection
    {
        return Connection::query()->where('customer_id', $this->customer->id)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where("{$prefix}_a_id", $x->id)->where("{$prefix}_b_id", $y->id))
                ->orWhere(fn ($q) => $q->where("{$prefix}_a_id", $y->id)->where("{$prefix}_b_id", $x->id)))
            ->first();
    }

    private function vlanId(?int $vid, ?string $siteId): ?string
    {
        if (! $vid) {
            return null;
        }
        $candidates = Vlan::query()->where('customer_id', $this->customer->id)->where('vid', $vid)->get();
        $vlan = $candidates->firstWhere('site_id', $siteId) ?? $candidates->firstWhere('site_id', null) ?? ($candidates->count() === 1 ? $candidates->first() : null);

        return $vlan?->id ?? throw new InvalidArgumentException(__('VLAN :vid gibt es nicht (erst im Bereich VLANs anlegen).', ['vid' => $vid]));
    }

    /** Standort aus der Spalte site; leer = Hauptstandort (required) bzw. kundenweit */
    private function siteFor(array $data, bool $required = false): ?string
    {
        $name = $data['site'] ?? null;
        if ($name) {
            return $this->sites[$this->key($name)] ?? throw new InvalidArgumentException(__('Standort „:name“ gibt es nicht.', ['name' => $name]));
        }
        if ($required && ! $this->primarySite) {
            throw new InvalidArgumentException(__('Der Kunde hat keinen Standort.'));
        }

        return $required ? $this->primarySite : null;
    }

    /** @template T of Model @param class-string<T> $class @return T|null */
    private function byId(string $class, ?string $id): ?Model
    {
        if (! $id) {
            return null;
        }
        $model = $class === DevicePort::class
            ? DevicePort::query()->whereKey($id)->whereHas('device', fn ($q) => $q->where('customer_id', $this->customer->id))->first()
            : $class::query()->whereKey($id)->where('customer_id', $this->customer->id)->first();

        return $model ?? throw new InvalidArgumentException(__('Die id gehört nicht zu diesem Kunden.'));
    }

    /** Werte vorhandener Spalten; leere Pflichtfelder bleiben unverändert */
    private function present(array $data, array $fields, array $required = []): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data) && ! ($data[$field] === null && in_array($field, $required, true))) {
                $out[$field] = $data[$field];
            }
        }

        return $out;
    }

    /**
     * Eigene Felder einer Zeile prüfen (#59). Leere Zelle = Wert entfernen.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function customValues(string $entity, array $row): ?array
    {
        $kind = Schema::CUSTOM_ENTITIES[$entity] ?? null;
        $values = [];
        foreach ($row as $column => $value) {
            if (str_starts_with((string) $column, Schema::CUSTOM_PREFIX)) {
                $values[substr($column, strlen(Schema::CUSTOM_PREFIX))] = is_string($value) && trim($value) === '' ? null : $value;
            }
        }
        if (! $kind || ! $values) {
            return null;
        }
        $fields = CustomFields::definitions($kind, $this->customer->id)->keyBy('key');
        $errors = [];
        foreach ($values as $key => $value) {
            if ($value !== null && ($problem = CustomFields::problem($fields[$key], $value))) {
                $errors[] = $problem;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['custom' => $errors]);
        }

        return [$kind, $values];
    }

    /** Speichert und liefert die geänderten Felder (ohne Zeitstempel) */
    private function save(Model $model): array
    {
        $class = [Device::class => 'device', Location::class => 'location', DevicePort::class => 'port', Connection::class => 'connection'][$model::class] ?? null;
        if ($this->pendingCustom && $class === $this->pendingCustom[0]) {
            $model->custom = CustomFields::merge($model->custom, $this->pendingCustom[1], $class, $this->customer->id);
            $this->pendingCustom = null;
        }
        $changes = $model->exists ? array_keys(array_diff_key($model->getDirty(), array_flip(['updated_at']))) : [];
        if (! $model->exists || $changes) {
            $model->save();
        }

        return $changes;
    }

    private function validate(array $row, array $rules, array $booleans = []): array
    {
        foreach ($booleans as $field) {
            if (array_key_exists($field, $row) && is_string($row[$field])) {
                $v = mb_strtolower(trim($row[$field]));
                $row[$field] = in_array($v, self::BOOLEAN_TRUE, true) ? true : (in_array($v, self::BOOLEAN_FALSE, true) ? false : $row[$field]);
            }
        }
        foreach ($row as $k => $v) {
            if (is_string($v) && trim($v) === '') {
                $row[$k] = null;
            }
        }

        return Validator::make($row, $rules, [], array_combine(array_keys($rules), array_keys($rules)))->validate();
    }

    private function segments(string $path): array
    {
        $segments = array_values(array_filter(array_map('trim', explode('/', $path)), fn ($s) => $s !== ''));
        if (! $segments) {
            throw new InvalidArgumentException(__('Leerer Pfad.'));
        }

        return $segments;
    }

    private function key(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function result(string $entity, int $line, string $action, ?string $label, array $changes = [], array $errors = []): void
    {
        $this->results[] = ['entity' => $entity, 'line' => $line, 'action' => $action, 'label' => $label, 'changes' => $changes, 'errors' => $errors];
        $this->summary[$entity][$action === 'error' ? 'errors' : $action]++;
    }

    private function guessLabel(string $entity, array $row): ?string
    {
        return match ($entity) {
            'locations' => $row['path'] ?? null,
            'vlans' => isset($row['vid']) ? "VLAN {$row['vid']}" : null,
            'ip_ranges' => $row['cidr'] ?? null,
            'wlans' => $row['ssid'] ?? null,
            'devices' => $row['name'] ?? null,
            'ports' => trim(($row['device'] ?? '').' · '.($row['name'] ?? ''), ' ·') ?: null,
            'connections' => trim(($row['a_device'] ?? $row['expected_a_device'] ?? '').' ↔ '.($row['b_device'] ?? $row['expected_b_device'] ?? ''), ' ↔') ?: null,
        };
    }

    private function errorCount(): int
    {
        return array_sum(array_column($this->summary, 'errors'));
    }

    private function describe(): string
    {
        return collect($this->summary)->map(fn ($s, $e) => __(':label :created neu, :updated geändert', ['label' => __(Schema::ENTITIES[$e]['label']), 'created' => $s['created'], 'updated' => $s['updated']]))->implode('; ');
    }
}
