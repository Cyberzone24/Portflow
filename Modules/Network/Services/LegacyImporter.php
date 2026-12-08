<?php

namespace Modules\Network\Services;

use App\Models\User;
use App\Support\Mac;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\LifecycleEvent;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use RuntimeException;

/**
 * Übernahme einer alten Portflow-Datenbank (DEV bzw. main), siehe docs/analyse/03 § 2.
 *
 * - Region (Location-Typ 0) → Kunde: per Zuordnung (--map), Name bzw. Kundennummer oder ein fester Kunde (--customer)
 * - Gebäudekomplex (2) → Standort, Gebäude (4) / Raum (6) / Rack (8) → Orte
 * - Geräte, Ports (mit IP), Port-VLANs, Verbindungen (Ist und Soll), VLANs, IP-Bereiche, Journal, Lifecycle
 * - Jeder alte Datensatz steht in legacy_import_map: ein zweiter Lauf aktualisiert statt zu duplizieren
 * - Alles in einer Transaktion; ohne $commit wird am Ende zurückgerollt (Trockenlauf mit vollständigem Bericht)
 */
class LegacyImporter
{
    public const STATUS = [0 => 'active', 2 => 'deactivated', 4 => 'offline', 6 => 'unused'];

    public const PORT_TYPES = [0 => 'c14', 1 => 'c20', 2 => 'c13', 3 => 'c19', 4 => 'schuko', 5 => 'cee', 10 => 'rj45', 11 => 'sfp', 12 => 'qsfp',
        13 => 'mpo', 20 => 'mgmt', 21 => 'console', 30 => 'lc', 31 => 'sc', 40 => 'bnc', 99 => 'other'];

    public const DEVICE_TYPES = ['accesspoint' => 'access_point', 'access_point' => 'access_point', 'ap' => 'access_point', 'sensor' => 'iot',
        'loadbalancer' => 'other', '--' => 'other', '' => 'other', 'usv' => 'ups', 'dose' => 'net_outlet', 'outlet' => 'net_outlet', 'laptop' => 'notebook',
        'pc' => 'desktop', 'computer' => 'desktop', 'telefon' => 'phone', 'patch_panel' => 'patchpanel'];

    /** Bezeichnung im Bericht */
    private const ENTITY = [Location::class => 'locations', Device::class => 'devices', DevicePort::class => 'ports', Vlan::class => 'vlans',
        IpRange::class => 'ip_ranges', Connection::class => 'connections', LifecycleEvent::class => 'lifecycle'];

    private ConnectionInterface $src;

    private array $options;

    /** @var array<string, array{created: int, updated: int, skipped: int}> */
    private array $counts = [];

    private array $warnings = [];

    /** uuid → Zeile (mit Metadaten) */
    private array $locations = [];

    /** Region-UUID → Customer|null */
    private array $regionCustomers = [];

    /** source_table|source_id → Model */
    private array $targets = [];

    private array $users = [];

    /** @param  string  $connection  Name der Quell-Verbindung (config/database.php) */
    public function __construct(string $connection = 'legacy')
    {
        $this->src = DB::connection($connection);
    }

    /**
     * @param  array{customer?: ?string, map?: array<string, string>, commit?: bool, include_templates?: bool}  $options
     * @return array{counts: array, warnings: list<string>, committed: bool}
     */
    public function run(array $options = []): array
    {
        $this->options = $options + ['customer' => null, 'map' => [], 'commit' => false, 'include_templates' => false];
        $this->counts = $this->warnings = $this->targets = $this->regionCustomers = [];

        DB::beginTransaction();
        try {
            $this->importLocations();
            $this->importDevices();
            $this->importPorts();
            $this->importVlansAndRanges();
            $this->importPortVlans();
            $this->importConnections();
            $this->importJournal();
            $this->importLifecycle();
            $this->options['commit'] ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['counts' => $this->counts, 'warnings' => $this->warnings, 'committed' => (bool) $this->options['commit']];
    }

    // --- Orte und Kunden ----------------------------------------------------------------------

    private function importLocations(): void
    {
        $rows = $this->rows('location', 'l');
        $this->locations = $rows->keyBy('uuid')->all();

        // Wurzel-Kunde je Region
        foreach ($rows->where('type', 0) as $region) {
            $this->regionCustomers[$region->uuid] = $this->resolveCustomer($region);
        }

        // Eltern vor Kindern: nach Tiefe sortieren
        $sorted = $rows->sortBy(fn ($l) => $this->depth($l->uuid))->values();
        foreach ($sorted as $l) {
            $type = (int) $l->type;
            if ($type === 0) {
                continue;
            }
            $customer = $this->customerForLocation($l->uuid);
            if (! $customer) {
                $this->skip('locations', "Ort „{$l->caption}“: kein Kunde zuordenbar (Region fehlt oder unbekannt, --customer/--map).");

                continue;
            }
            if ($type === 2) {
                $this->upsertSite($l, $customer);

                continue;
            }
            $locType = [4 => Location::BUILDING, 6 => Location::ROOM, 8 => Location::RACK][$type] ?? null;
            if (! $locType) {
                $this->skip('locations', "Ort „{$l->caption}“: unbekannter Typ {$type}.");

                continue;
            }
            $site = $this->siteForLocation($l->uuid, $customer);
            $parent = $this->parentLocation($l->parent_location);
            if ($parent && ! in_array($parent->type, Location::ALLOWED_PARENTS[$locType], true)) {
                $this->warn("Ort „{$l->caption}“ ({$locType}) unter „{$parent->name}“ ({$parent->type}) ist nicht erlaubt; direkt unter dem Standort angelegt.");
                $parent = null;
            }
            if ($locType === Location::BUILDING) {
                $parent = null;
            }

            $this->upsert('location', $l->uuid, Location::class, [
                'customer_id' => $customer->id, 'site_id' => $site->id, 'parent_id' => $parent?->id, 'type' => $locType,
                'name' => $this->caption($l->caption, 'Ort'), 'status' => $this->status($l->status), 'description' => $this->text($l->description),
                'rack_units' => $locType === Location::RACK ? $this->rackUnits($l->size) : null,
            ], $customer->id, $this->layout($l));
        }
    }

    private function resolveCustomer(object $region): ?Customer
    {
        $name = trim((string) $region->caption);
        $key = $this->options['map'][$name] ?? $this->options['customer'];
        $customer = $key ? $this->findCustomer($key) : null;
        $customer ??= Customer::query()->where('customer_number', $name)->first()
            ?? Customer::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        if (! $customer) {
            $this->warn("Region „{$name}“: kein Kunde gefunden (Zuordnung mit --map=\"{$name}=Kundennummer\").");
        }

        return $customer;
    }

    private function findCustomer(string $key): ?Customer
    {
        return Str::isUuid($key) ? Customer::query()->find($key) : Customer::query()->where('customer_number', $key)->first();
    }

    private function customerForLocation(?string $uuid): ?Customer
    {
        $region = $this->ancestor($uuid, 0);
        if ($region) {
            return $this->regionCustomers[$region->uuid] ?? null;
        }

        return $this->options['customer'] ? $this->findCustomer($this->options['customer']) : null;
    }

    private function siteForLocation(string $uuid, Customer $customer): Site
    {
        $complex = $this->ancestor($uuid, 2);
        if ($complex && ($site = $this->targets['location|'.$complex->uuid] ?? null)) {
            return $site;
        }

        // Ohne Gebäudekomplex: Hauptstandort des Kunden (oder neu, benannt nach der Region bzw. dem Kunden)
        return $this->targets['site|'.$customer->id] ??= Site::query()->where('customer_id', $customer->id)->orderByDesc('is_primary')->orderBy('created_at')->first()
            ?? Site::create(['customer_id' => $customer->id, 'name' => $customer->name, 'is_primary' => true, 'source' => Site::SOURCE_MANUAL,
                'notes' => 'Beim Import aus Portflow DEV angelegt']);
    }

    private function upsertSite(object $l, Customer $customer): void
    {
        $name = $this->caption($l->caption, 'Standort');
        $existing = $this->mapped('location', $l->uuid);
        $site = $existing ? Site::query()->find($existing->target_id) : null;
        $site ??= Site::query()->where('customer_id', $customer->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        $created = ! $site;
        $site ??= new Site(['customer_id' => $customer->id, 'source' => Site::SOURCE_MANUAL, 'is_primary' => false]);
        $site->fill(['name' => $name, 'notes' => $this->text($l->description) ?? $site->notes])->save();
        $this->remember('location', $l->uuid, $site, $customer->id, null);
        $this->count('sites', $created ? 'created' : 'updated');
    }

    private function parentLocation(?string $uuid): ?Location
    {
        $model = $uuid ? ($this->targets['location|'.$uuid] ?? null) : null;

        return $model instanceof Location ? $model : null;
    }

    private function ancestor(?string $uuid, int $type): ?object
    {
        for ($i = 0; $uuid && $i < 32; $i++) {
            $l = $this->locations[$uuid] ?? null;
            if (! $l) {
                return null;
            }
            if ((int) $l->type === $type) {
                return $l;
            }
            $uuid = $l->parent_location;
        }

        return null;
    }

    private function depth(string $uuid): int
    {
        $d = 0;
        for ($l = $this->locations[$uuid] ?? null; $l && $l->parent_location && $d < 32; $l = $this->locations[$l->parent_location] ?? null) {
            $d++;
        }

        return $d;
    }

    // --- Geräte und Ports ---------------------------------------------------------------------

    private function importDevices(): void
    {
        foreach ($this->rows('device', 'd') as $d) {
            if ($d->template && ! $this->options['include_templates']) {
                $this->skip('devices', "Gerätevorlage „{$d->caption}“ übersprungen (--include-templates).", false);

                continue;
            }
            $customer = $this->customerForLocation($d->location ?? $d->expected_location);
            if (! $customer) {
                $this->skip('devices', "Gerät „{$d->caption}“: kein Kunde zuordenbar (ohne Ort bzw. Region unbekannt).");

                continue;
            }
            $location = $this->parentLocation($d->location);
            $expected = $this->parentLocation($d->expected_location);
            $type = $this->deviceType($d->type, $d->caption);
            $name = $this->caption($d->caption, 'Gerät');
            preg_match('/-U(\d+)$/i', $name, $unit);
            $position = $this->json($d->position);

            $this->upsert('device', $d->uuid, Device::class, [
                'customer_id' => $customer->id,
                'site_id' => ($location ?? $expected)?->site_id ?? $this->siteForLocation((string) ($d->location ?? $d->expected_location), $customer)->id,
                'location_id' => $location?->id, 'expected_location_id' => $expected?->id,
                'name' => $name, 'type' => $type, 'status' => $this->status($d->status),
                'manufacturer' => $this->text($d->manufacturer), 'model' => $this->text($d->model), 'serial' => $this->text($d->serial), 'asset_tag' => $this->text($d->asset),
                'rack_position' => isset($position['u']) ? (int) $position['u'] : null, 'rack_units' => $this->rackUnits($d->size),
                'stack_group' => $d->item_group, 'stack_unit' => $d->item_group && $unit ? (int) $unit[1] : null,
                'description' => $this->text($d->description), 'source' => 'import',
            ], $customer->id, (($this->layout($d) ?? []) + ($d->template ? ['template' => true] : [])) ?: null);
        }
    }

    private function importPorts(): void
    {
        $ips = $this->src->table('device_port_ip')->get()->keyBy('uuid');
        $ports = $this->rows('device_port', 'dp')->groupBy('device');
        foreach ($ports as $deviceUuid => $list) {
            $device = $this->targets['device|'.$deviceUuid] ?? null;
            if (! $device) {
                $this->count('ports', 'skipped', $list->count());

                continue;
            }
            $sorted = $list->sortBy(fn ($p) => $p->caption, SORT_NATURAL | SORT_FLAG_CASE)->values();
            foreach ($sorted as $i => $p) {
                $ip = $p->device_port_ip ? $ips->get($p->device_port_ip) : null;
                $this->upsert('device_port', $p->uuid, DevicePort::class, [
                    'device_id' => $device->id, 'name' => $this->caption($p->caption, 'Port '.($i + 1)), 'sort' => $i + 1,
                    'type' => self::PORT_TYPES[(int) $p->type] ?? 'other', 'status' => $this->status($p->status),
                    'coupling' => (bool) $p->coupling, 'poe' => (bool) $p->poe, 'description' => $this->text($p->description),
                    'mac_address' => Mac::normalize($p->mac_address), 'speed' => $this->int($p->speed), 'expected_speed' => $this->int($p->expected_speed),
                    'ip' => $this->ip($ip?->ip), 'expected_ip' => $this->ip($ip?->expected_ip),
                    'hostname' => $this->text($ip?->hostname), 'expected_hostname' => $this->text($ip?->expected_hostname),
                    'dhcp' => $ip?->dhcp_address, 'expected_dhcp' => $ip?->expected_dhcp_address,
                ], $device->customer_id, $this->layout($p));
            }
        }
    }

    // --- Netze --------------------------------------------------------------------------------

    private function importVlansAndRanges(): void
    {
        $vlans = $this->rows('vlan', 'v');
        $ranges = $this->rows('ip_range', 'r')->keyBy('uuid');
        // Kunde eines VLANs: über die Ports, die es nutzen; sonst --customer
        $usage = $this->src->table('device_port_vlan')->get();
        $fallback = $this->options['customer'] ? $this->findCustomer($this->options['customer']) : null;
        $rangeCustomer = [];

        foreach ($vlans as $v) {
            $customerIds = $usage->filter(fn ($u) => $u->vlan === $v->uuid || $u->expected_vlan === $v->uuid)
                ->map(fn ($u) => ($this->targets['device_port|'.$u->device_port] ?? null)?->device?->customer_id)->filter()->unique()->values();
            $customerId = $customerIds->count() === 1 ? $customerIds->first() : $fallback?->id;
            $vid = (int) preg_replace('/\D/', '', (string) $v->vlan);
            if (! $customerId || $vid < 1 || $vid > 4094) {
                $this->skip('vlans', "VLAN „{$v->caption}“ ({$v->vlan}): ".($customerId ? 'ungültige VLAN-ID' : ($customerIds->count() > 1 ? 'von mehreren Kunden genutzt' : 'kein Kunde zuordenbar (--customer)')).'.');

                continue;
            }
            $vlan = $this->upsert('vlan', $v->uuid, Vlan::class, [
                'customer_id' => $customerId, 'vid' => $vid, 'name' => $this->caption($v->caption, "VLAN {$vid}"),
                'description' => $this->text($v->description), 'source' => 'import',
            ], $customerId);
            if ($v->ip_range) {
                $rangeCustomer[$v->ip_range] = [$customerId, $vlan->id];
            }
        }

        foreach ($ranges as $r) {
            [$customerId, $vlanId] = $rangeCustomer[$r->uuid] ?? [$fallback?->id, null];
            if (! $customerId) {
                $this->skip('ip_ranges', "IP-Bereich {$r->ip_range}: kein Kunde zuordenbar (--customer).");

                continue;
            }
            $this->upsert('ip_range', $r->uuid, IpRange::class, [
                'customer_id' => $customerId, 'vlan_id' => $vlanId, 'name' => $this->text($r->caption), 'cidr' => (string) $r->ip_range,
                'gateway' => $this->ip($r->gateway), 'dns_servers' => $this->text($r->dns_server), 'dns_zone' => $this->text($r->dns_zone),
                'dhcp_server' => $this->text($r->dhcp_server), 'source' => 'import',
            ], $customerId);
        }
    }

    private function importPortVlans(): void
    {
        $vids = Vlan::query()->whereIn('id', collect($this->targets)->filter(fn ($m) => $m instanceof Vlan)->map->id->values())->pluck('vid', 'id');
        foreach ($this->src->table('device_port_vlan')->get() as $pv) {
            $port = $this->targets['device_port|'.$pv->device_port] ?? null;
            if (! $port) {
                $this->count('port_vlans', 'skipped');

                continue;
            }
            foreach ([[$pv->vlan, $pv->tagged, false], [$pv->expected_vlan, $pv->expected_tagged, true]] as [$vlanUuid, $tagged, $expected]) {
                $vlan = $vlanUuid ? ($this->targets['vlan|'.$vlanUuid] ?? null) : null;
                if (! $vlan) {
                    continue;
                }
                $row = ['device_port_id' => $port->id, 'vlan' => $vids[$vlan->id] ?? $vlan->vid, 'is_expected' => $expected];
                $exists = DB::table('device_port_vlans')->where($row)->exists();
                DB::table('device_port_vlans')->updateOrInsert($row, ['tagged' => (bool) $tagged, 'updated_at' => now()] + ($exists ? [] : ['created_at' => now()]));
                $this->count('port_vlans', $exists ? 'updated' : 'created');
            }
        }
    }

    // --- Verbindungen ------------------------------------------------------------------------

    private function importConnections(): void
    {
        foreach ($this->rows('connection', 'c') as $c) {
            $ports = [];
            foreach (['port_a_id' => $c->device_port_source, 'port_b_id' => $c->device_port_destination,
                'expected_port_a_id' => $c->expected_device_port_source, 'expected_port_b_id' => $c->expected_device_port_destination] as $field => $uuid) {
                $ports[$field] = $uuid ? ($this->targets['device_port|'.$uuid] ?? null) : null;
            }
            $customers = collect($ports)->filter()->map(fn (DevicePort $p) => $p->device->customer_id)->unique();
            if ($customers->count() !== 1) {
                $this->skip('connections', "Verbindung „{$c->caption}“: ".($customers->isEmpty() ? 'keine übernommenen Endpunkte' : 'Endpunkte bei verschiedenen Kunden').'.');

                continue;
            }
            $this->upsert('connection', $c->uuid, Connection::class, collect($ports)->map(fn ($p) => $p?->id)->all() + [
                'customer_id' => $customers->first(), 'cable_name' => $this->text($c->caption) ?? $this->text($c->cable_name),
                'cable_type' => $this->text($c->type), 'length_m' => $c->length !== null ? (float) $c->length : null,
                'crossover' => (bool) $c->crossover, 'speed' => $this->int($c->speed), 'group' => $c->item_group,
                'status' => $this->status($c->status), 'source' => 'import', 'description' => $this->text($c->description),
            ], $customers->first());
        }
    }

    // --- Journal und Lifecycle ----------------------------------------------------------------

    private function importJournal(): void
    {
        $tables = ['connection' => 'connection', 'device' => 'device', 'device_port' => 'device_port', 'location' => 'location', 'vlan' => 'vlan', 'ip_range' => 'ip_range'];
        foreach ($this->rows('journal', 'j') as $j) {
            $subject = isset($tables[$j->reference_table]) ? ($this->targets[$tables[$j->reference_table].'|'.$j->reference_uuid] ?? null) : null;
            $customerId = $subject ? $this->customerIdOf($subject) : null;
            if (! $subject || ! $customerId || $this->mapped('journal', $j->uuid)) {
                $this->count('journal', $subject && $customerId ? 'updated' : 'skipped');

                continue;
            }
            $entry = JournalEntry::create([
                'customer_id' => $customerId, 'subject_type' => class_basename($subject), 'subject_id' => (string) $subject->getKey(),
                'user_id' => $this->userId($j->users), 'source' => 'import', 'action' => Str::limit((string) ($j->caption ?: 'legacy'), 50, ''),
                'message' => $this->text($j->description) ?? (string) $j->caption, 'data' => ['legacy' => true, 'legacy_user' => $this->users[$j->users] ?? null],
            ]);
            if ($j->created) {
                $entry->forceFill(['created_at' => Carbon::parse($j->created)])->save();
            }
            $this->remember('journal', $j->uuid, $entry, $customerId, null);
            $this->count('journal', 'created');
        }
    }

    private function importLifecycle(): void
    {
        foreach ($this->rows('device_lifecycle', 'dl') as $e) {
            $device = $this->targets['device|'.$e->device] ?? null;
            if (! $device || ! $e->value_date) {
                $this->count('lifecycle', 'skipped');

                continue;
            }
            $event = $this->lifecycleEvent((string) $e->event_type);
            $note = trim(implode(' – ', array_filter([$this->text($e->caption), $this->text($e->description), $event === 'other' ? "DEV: {$e->event_type}" : null])));
            $this->upsert('device_lifecycle', $e->uuid, LifecycleEvent::class, [
                'device_id' => $device->id, 'event' => $event, 'date' => $e->value_date, 'note' => $note ?: null,
            ], $device->customer_id);
        }
    }

    // --- Hilfen -------------------------------------------------------------------------------

    /** Zeilen einer DEV-Tabelle mit den Feldern der 1:1-Metadaten */
    private function rows(string $table, string $alias): Collection
    {
        if ($this->users === []) {
            $this->users = $this->src->table('users')->pluck('username', 'uuid')->all();
        }

        return $this->src->table("{$table} as {$alias}")
            ->leftJoin('metadata as m', 'm.uuid', '=', "{$alias}.metadata")
            ->select("{$alias}.*", 'm.caption', 'm.description', 'm.status', 'm.tags', 'm.users', 'm.created', 'm.changed')
            ->get();
    }

    private function upsert(string $sourceTable, string $sourceId, string $class, array $attributes, ?string $customerId, ?array $data = null): Model
    {
        $map = $this->mapped($sourceTable, $sourceId);
        /** @var Model|null $model */
        $model = $map ? $class::query()->find($map->target_id) : null;
        $created = ! $model;
        $model ??= new $class;
        $model->fill($attributes)->save();
        $this->remember($sourceTable, $sourceId, $model, $customerId, $data);
        $this->count(self::ENTITY[$class] ?? class_basename($class), $created ? 'created' : 'updated');

        return $model;
    }

    private function mapped(string $table, string $id): ?object
    {
        return DB::table('legacy_import_map')->where('source_table', $table)->where('source_id', $id)->first();
    }

    private function remember(string $table, string $id, Model $model, ?string $customerId, ?array $data): void
    {
        $this->targets["{$table}|{$id}"] = $model;
        $values = ['target_type' => class_basename($model), 'target_id' => (string) $model->getKey(), 'customer_id' => $customerId,
            'data' => $data ? json_encode($data) : null, 'updated_at' => now()];
        $exists = DB::table('legacy_import_map')->where('source_table', $table)->where('source_id', $id)->exists();
        DB::table('legacy_import_map')->updateOrInsert(['source_table' => $table, 'source_id' => $id], $values + ($exists ? [] : ['created_at' => now()]));
    }

    private function customerIdOf(Model $model): ?string
    {
        return $model->customer_id ?? ($model instanceof DevicePort ? $model->device?->customer_id : null);
    }

    private function userId(?string $legacyUser): ?int
    {
        $name = $legacyUser ? ($this->users[$legacyUser] ?? null) : null;

        return $name ? User::query()->where('username', $name)->value('id') : null;
    }

    private function deviceType(?string $type, ?string $caption): string
    {
        $t = mb_strtolower(trim((string) $type));
        if (array_key_exists($t, config('network.device_types'))) {
            return $t;
        }
        if (isset(self::DEVICE_TYPES[$t])) {
            return self::DEVICE_TYPES[$t];
        }
        $this->warn("Gerät „{$caption}“: unbekannter Typ „{$type}“ → Sonstiges.");

        return 'other';
    }

    private function lifecycleEvent(string $type): string
    {
        $t = mb_strtolower($type);
        foreach (['purchased' => 'purchas|kauf|bestell', 'installed' => 'install|inbetrieb|deploy', 'warranty_end' => 'warrant|garantie',
            'end_of_sale' => 'end_of_sale|eol|end of sale', 'end_of_support' => 'support|eos', 'replaced' => 'replac|ersetz|tausch', 'retired' => 'retir|decom|außer|ausser|entsorg'] as $event => $pattern) {
            if (preg_match("/{$pattern}/", $t)) {
                return $event;
            }
        }

        return 'other';
    }

    private function status(mixed $code): string
    {
        return self::STATUS[(int) $code] ?? 'active';
    }

    private function caption(?string $value, string $fallback): string
    {
        return Str::limit(trim((string) $value), 255, '') ?: $fallback;
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim(html_entity_decode($value, ENT_QUOTES)) : $value;

        return $value === null || $value === '' ? null : (string) $value;
    }

    private function int(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) round((float) $value);
    }

    private function ip(?string $value): ?string
    {
        $ip = $value ? explode('/', $value)[0] : null;

        return $ip && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private function json(?string $value): array
    {
        $decoded = $value ? json_decode(html_entity_decode($value, ENT_QUOTES), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function rackUnits(?string $size): ?int
    {
        $s = $this->json($size);
        $u = $s['u'] ?? $s['units'] ?? null;

        return $u !== null && (int) $u > 0 ? (int) $u : null;
    }

    /** 3D-Lage aus DEV aufheben (Position/Rotation/Größe), für die spätere 3D-Ansicht */
    private function layout(object $row): ?array
    {
        $data = array_filter(['position' => $this->json($row->position ?? null), 'rotation' => $this->json($row->rotation ?? null), 'size' => $this->json($row->size ?? null)]);

        return $data ?: null;
    }

    private function count(string $entity, string $what, int $n = 1): void
    {
        $this->counts[$entity] ??= ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $this->counts[$entity][$what] += $n;
    }

    private function skip(string $entity, string $message, bool $warn = true): void
    {
        $this->count($entity, 'skipped');
        if ($warn) {
            $this->warn($message);
        }
    }

    private function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    public static function assertReadable(ConnectionInterface $source): void
    {
        foreach (['metadata', 'location', 'device', 'device_port', 'connection'] as $table) {
            if (! $source->getSchemaBuilder()->hasTable($table)) {
                throw new RuntimeException("Quelle ist keine Portflow-Datenbank (Tabelle „{$table}“ fehlt).");
            }
        }
    }
}
