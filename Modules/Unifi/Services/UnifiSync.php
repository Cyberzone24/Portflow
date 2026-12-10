<?php

namespace Modules\Unifi\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Cybertools\Models\CybertoolsDevice;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\Concerns\WritesObservedPorts;
use Modules\Network\Support\PortNames;
use Modules\Unifi\Models\UnifiConsole;

/**
 * Lesender UniFi-Abgleich: schreibt ausschließlich Ist-Daten (Selbstdokumentation).
 *
 * - Geräte: Zuordnung über MAC (external_id bzw. mac_address), Seriennummer oder eindeutigen Namen;
 *   neue Geräte landen ohne Ort im „Eingangskorb“. Name, Ort und Typ bestehender Geräte bleiben unangetastet.
 * - Ports: Zuordnung über den UniFi-Portindex bzw. „Port <n>“; Ist-Status, Geschwindigkeit, PoE, VLANs.
 *   Soll-VLANs werden nur bei neu angelegten Ports aus dem Ist übernommen.
 * - LLDP und Uplinks als Nachbarn, Clients als Sichtungen (MAC an Port).
 * - Netze als VLANs und IP-Bereiche (eigene Einträge werden ergänzt, nicht überschrieben).
 * - WLANs mit Sicherheitseinstellungen; in UniFi gelöschte SSIDs werden entfernt.
 */
class UnifiSync
{
    use WritesObservedPorts;

    public const SOURCE = 'unifi';

    protected array $stats = [];

    public function run(UnifiConsole $console): array
    {
        try {
            $collector = new UnifiCollector(UnifiClient::forConsole($console), (int) config('unifi.max_device_details', 300));
            $snapshot = $collector->collect($console->unifi_site);
            $stats = $this->apply($console, $snapshot);
        } catch (UnifiConnectionException|UnifiSyncException $e) {
            $console->forceFill(['last_sync_at' => now(), 'last_sync_status' => 'failed', 'last_sync_error' => $e->getMessage()])->save();
            throw $e;
        }

        $console->forceFill([
            'last_sync_at' => now(),
            'last_sync_status' => $snapshot['warnings'] ? 'partial' : 'ok',
            'last_sync_error' => $snapshot['warnings'] ? implode("\n", $snapshot['warnings']) : null,
            'last_sync_stats' => $stats,
        ])->save();
        NetworkObserved::dispatch($console->customer_id, self::SOURCE);

        return $stats;
    }

    /** Snapshot (siehe UnifiMapper) in die Netzwerkdokumentation des Kunden schreiben */
    public function apply(UnifiConsole $console, array $snapshot): array
    {
        $this->stats = [
            'api' => $snapshot['api'] ?? null, 'site' => $snapshot['site']['name'] ?? null,
            'devices' => 0, 'devices_created' => 0, 'devices_offline' => 0, 'ports' => 0, 'ports_created' => 0, 'vlan_changes' => 0,
            'neighbors' => 0, 'clients' => 0, 'clients_unmatched' => 0, 'vlans_created' => 0, 'ip_ranges_created' => 0,
            'wlans' => 0, 'wlans_created' => 0, 'wlans_removed' => 0,
        ];

        DB::transaction(function () use ($console, $snapshot) {
            $this->syncNetworks($console, $snapshot['networks'] ?? []);
            if (isset($snapshot['wlans'])) {
                $this->syncWlans($console, $snapshot['wlans']);
            }

            $existing = Device::query()->where('customer_id', $console->customer_id)->get();
            $byMac = [];
            $portsByDevice = [];
            foreach ($snapshot['devices'] ?? [] as $observed) {
                $device = $this->syncDevice($console, $observed, $existing);
                $byMac[$observed['mac']] = $device;
                $this->stats['devices']++;
                if (! $observed['online']) {
                    $this->stats['devices_offline']++;

                    continue; // Port-Tabelle eines Offline-Geräts ist veraltet
                }
                $portsByDevice[$device->id] = $this->syncPorts($device, $observed['ports'], $device->wasRecentlyCreated);
                $this->syncNeighbors($device, $observed['neighbors'], $portsByDevice[$device->id]);
            }
            $this->syncClients($snapshot['clients'] ?? [], $byMac, $portsByDevice);
        });

        return $this->stats;
    }

    // ---------------------------------------------------------------- Geräte

    protected function syncDevice(UnifiConsole $console, array $o, Collection $existing): Device
    {
        $device = $this->matchDevice($o, $existing);
        $now = now();

        if (! $device) {
            $device = Device::create([
                'customer_id' => $console->customer_id,
                'site_id' => $console->site_id,
                'name' => $o['name'],
                'type' => $o['type'],
                'manufacturer' => 'Ubiquiti',
                'model' => $o['model'],
                'serial' => $o['serial'],
                'mac_address' => $o['mac'],
                'mgmt_ip' => $o['ip'],
                'firmware' => $o['firmware'],
                'source' => self::SOURCE,
                'external_id' => $o['mac'],
                'last_observed_at' => $o['online'] ? $now : null,
                'cybertools_device_id' => $this->cybertoolsId($console->customer_id, $o),
            ]);
            $existing->push($device);
            $this->stats['devices_created']++;
            JournalEntry::record($device, $console->customer_id, self::SOURCE, 'device_discovered',
                __('Neues Gerät aus UniFi: :name (:model, :mac)', ['name' => $o['name'], 'model' => $o['model'], 'mac' => $o['mac']]), ['console' => $console->name]);

            return $device;
        }

        $changes = array_filter([
            'firmware' => $o['firmware'] && $device->firmware && $o['firmware'] !== $device->firmware ? [$device->firmware, $o['firmware']] : null,
            'mgmt_ip' => $o['ip'] && $device->mgmt_ip && $o['ip'] !== $device->mgmt_ip ? [$device->mgmt_ip, $o['ip']] : null,
        ]);
        $device->fill(array_filter([
            'external_id' => $device->external_id ?: $o['mac'],
            'mac_address' => $device->mac_address ?: $o['mac'],
            'manufacturer' => $device->manufacturer ?: 'Ubiquiti',
            'model' => $device->model ?: $o['model'],
            'serial' => $device->serial ?: $o['serial'],
            'site_id' => $device->site_id ?: $console->site_id,
            'firmware' => $o['firmware'],
            'mgmt_ip' => $o['ip'],
            'last_observed_at' => $o['online'] ? $now : null,
            'cybertools_device_id' => $device->cybertools_device_id ?: $this->cybertoolsId($console->customer_id, $o),
        ], fn ($v) => $v !== null))->save();

        foreach ($changes as $field => [$old, $new]) {
            $label = $field === 'firmware' ? 'Firmware' : 'Management-IP';
            JournalEntry::record($device, $console->customer_id, self::SOURCE, "{$field}_changed", "{$label}: {$old} → {$new}", compact('old', 'new'));
        }

        return $device;
    }

    protected function matchDevice(array $o, Collection $existing): ?Device
    {
        $mac = $o['mac'];
        $found = $existing->first(fn (Device $d) => $d->external_id === $mac || $d->mac_address === $mac)
            ?? ($o['serial'] ? $existing->first(fn (Device $d) => $d->serial && strcasecmp($d->serial, $o['serial']) === 0) : null);
        if ($found) {
            return $found;
        }
        // Von Hand dokumentiertes Gerät ohne MAC: nur bei eindeutigem Namen und passender Geräteklasse
        $byName = $existing->filter(fn (Device $d) => ! $d->mac_address && ! $d->external_id
            && $d->isInfrastructure() && mb_strtolower($d->name) === mb_strtolower($o['name']));

        return $byName->count() === 1 ? $byName->first() : null;
    }

    protected function cybertoolsId(string $customerId, array $o): ?int
    {
        if (! class_exists(CybertoolsDevice::class)) {
            return null;
        }
        $query = fn () => CybertoolsDevice::query()->notDeleted()->where('customer_id', $customerId);

        return $query()->withMac($o['mac'])->value('id')
            ?? ($o['serial'] ? $query()->where('serial_number', $o['serial'])->value('id') : null);
    }

    // ---------------------------------------------------------------- Ports

    /** @return array<int, DevicePort> Portindex → Port */
    protected function syncPorts(Device $device, array $observed, bool $deviceCreated): array
    {
        $ports = $device->ports()->with('vlans')->get();
        $result = [];
        $now = now();

        foreach ($observed as $o) {
            $idx = $o['idx'];
            $keys = array_filter([PortNames::matchKey(__('Port :idx', ['idx' => $idx])), PortNames::matchKey((string) $idx), $o['name'] ? PortNames::matchKey($o['name']) : null]);
            $port = $ports->first(fn (DevicePort $p) => $p->external_id === (string) $idx)
                ?? $ports->first(fn (DevicePort $p) => $p->external_id === null && in_array(PortNames::matchKey($p->name), $keys, true));
            $created = false;
            if (! $port) {
                $port = $device->ports()->create([
                    'name' => $this->freePortName($ports, __('Port :idx', ['idx' => $idx])),
                    'sort' => $idx,
                    'type' => $o['media'],
                    'poe' => $o['poe_capable'],
                ]);
                $port->setRelation('vlans', collect());
                $ports->push($port);
                $created = true;
                $this->stats['ports_created']++;
            }

            $port->fill([
                'external_id' => (string) $idx,
                'observed_name' => $o['name'],
                'oper_status' => $o['up'] ? 'up' : 'down',
                'admin_status' => $o['enabled'] ? 'up' : 'down',
                'speed' => $o['speed'],
                'poe_power_w' => $o['poe_power'],
                'observed_at' => $now,
            ]);
            if ($o['up']) {
                $port->last_active_on = $now->toDateString();
            }
            $port->save();

            if ($o['tagged_vlans'] !== null) {
                $this->syncPortVlans($device, $port, $o['native_vlan'], $o['tagged_vlans'], $created || $deviceCreated);
            }
            $result[$idx] = $port;
            $this->stats['ports']++;
        }

        return $result;
    }

    // ---------------------------------------------------------------- Nachbarn und Clients

    /** @param  array<int, DevicePort>  $ports */
    protected function syncNeighbors(Device $device, array $neighbors, array $ports): void
    {
        $now = now();
        $seen = [];
        foreach ($neighbors as $n) {
            $port = $ports[$n['port_idx']] ?? null;
            if (! $port) {
                continue;
            }
            $neighbor = DevicePortNeighbor::query()->firstOrNew([
                'device_port_id' => $port->id, 'remote_chassis_id' => $n['chassis_id'], 'remote_port_id' => $n['port_id'],
            ]);
            if (! $neighbor->exists) {
                $neighbor->fill(['source' => self::SOURCE, 'first_seen_at' => $now]);
            }
            $neighbor->fill(array_filter([
                'remote_sys_name' => $n['sys_name'], 'remote_port_desc' => $n['port_desc'], 'remote_mgmt_ip' => $n['mgmt_ip'],
            ], fn ($v) => $v !== null) + ['last_seen_at' => $now])->save();
            $seen[] = $neighbor->id;
            $this->stats['neighbors']++;
        }

        // Nicht mehr gemeldete UniFi-Nachbarn dieses Geräts entfernen (CLI/LLDP-Einträge bleiben)
        DevicePortNeighbor::query()->where('source', self::SOURCE)
            ->whereIn('device_port_id', $device->ports()->select('id'))
            ->whereNotIn('id', $seen)->delete();
    }

    /**
     * @param  array<string, Device>  $byMac
     * @param  array<string, array<int, DevicePort>>  $portsByDevice
     */
    protected function syncClients(array $clients, array $byMac, array $portsByDevice): void
    {
        $now = now();
        foreach ($clients as $c) {
            $device = $byMac[$c['sw_mac']] ?? null;
            $port = $device ? ($portsByDevice[$device->id][$c['sw_port']] ?? null) : null;
            if (! $port) {
                $this->stats['clients_unmatched']++;

                continue;
            }
            $seenAt = $c['last_seen'] ? now()->setTimestamp($c['last_seen']) : $now;
            $node = DevicePortNode::query()->firstOrNew(['device_port_id' => $port->id, 'mac_address' => $c['mac']]);
            if (! $node->exists) {
                $node->fill(['source' => self::SOURCE, 'first_seen_at' => $seenAt]);
            }
            $node->fill(array_filter(['ip' => $c['ip'], 'hostname' => $c['hostname'], 'vlan' => $c['vlan']], fn ($v) => $v !== null)
                + ['last_seen_at' => $seenAt])->save();
            $this->stats['clients']++;
        }

        // Alte Sichtungen aufräumen
        $portIds = collect($portsByDevice)->flatten()->pluck('id');
        if ($portIds->isNotEmpty()) {
            DevicePortNode::query()->where('source', self::SOURCE)->whereIn('device_port_id', $portIds)
                ->where('last_seen_at', '<', $now->copy()->subDays((int) config('unifi.node_retention_days', 90)))->delete();
        }
    }

    // ---------------------------------------------------------------- Netze

    protected function syncNetworks(UnifiConsole $console, array $networks): void
    {
        $customerId = $console->customer_id;
        foreach ($networks as $n) {
            $vlan = Vlan::query()->where('customer_id', $customerId)->where('source', self::SOURCE)->where('external_id', $n['id'])->first()
                ?? Vlan::query()->where('customer_id', $customerId)->where('vid', $n['vid'])
                    ->where(fn ($q) => $q->where('site_id', $console->site_id)->orWhereNull('site_id'))
                    ->orderByRaw('site_id is null')->first();
            if (! $vlan) {
                $vlan = Vlan::create(['customer_id' => $customerId, 'site_id' => $console->site_id, 'vid' => $n['vid'], 'name' => $n['name'],
                    'source' => self::SOURCE, 'external_id' => $n['id']]);
                $this->stats['vlans_created']++;
            } elseif ($vlan->source === self::SOURCE) {
                $vlan->update(['vid' => $n['vid'], 'name' => $n['name']]);
            } elseif (! $vlan->external_id) {
                $vlan->update(['external_id' => $n['id']]);
            }

            if (! $n['cidr']) {
                continue;
            }
            $range = IpRange::query()->where('customer_id', $customerId)
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('source', self::SOURCE)->where('external_id', $n['id']))->orWhere('cidr', $n['cidr']))
                ->first();
            $observed = [
                'cidr' => $n['cidr'], 'gateway' => $n['gateway'], 'dns_servers' => $n['dns'], 'dns_zone' => $n['domain'],
                'dhcp_start' => $n['dhcp_enabled'] ? $n['dhcp_start'] : null, 'dhcp_end' => $n['dhcp_enabled'] ? $n['dhcp_end'] : null,
            ];
            if (! $range) {
                IpRange::create($observed + ['customer_id' => $customerId, 'site_id' => $console->site_id, 'vlan_id' => $vlan->id,
                    'name' => $n['name'], 'source' => self::SOURCE, 'external_id' => $n['id']]);
                $this->stats['ip_ranges_created']++;
            } elseif ($range->source === self::SOURCE) {
                $range->update($observed + ['vlan_id' => $vlan->id, 'name' => $n['name']]);
            } else {
                // Eigener Eintrag: nur Lücken füllen
                $range->update(array_filter(['vlan_id' => $range->vlan_id ? null : $vlan->id, 'external_id' => $range->external_id ? null : $n['id']]
                    + collect($observed)->except('cidr')->filter(fn ($v, $k) => $v !== null && ! $range->{$k})->all()));
            }
        }
    }

    // ---------------------------------------------------------------- WLANs

    protected function syncWlans(UnifiConsole $console, array $wlans): void
    {
        $customerId = $console->customer_id;
        $vlans = Vlan::query()->where('customer_id', $customerId)
            ->where(fn ($q) => $q->where('site_id', $console->site_id)->orWhereNull('site_id'))
            ->orderByRaw('site_id is null')->get()->unique('vid')->keyBy('vid');
        $existing = Wlan::query()->where('customer_id', $customerId)->where('source', self::SOURCE)
            ->where(fn ($q) => $q->where('site_id', $console->site_id)->orWhereNull('site_id'))->get()->keyBy('external_id');

        $seen = [];
        foreach ($wlans as $w) {
            $seen[] = $w['id'];
            $values = collect($w)->only(['ssid', 'security', 'protocol', 'encryption', 'is_guest', 'client_isolation', 'hidden', 'enabled', 'band'])->all()
                + ['vlan_id' => $w['vid'] ? $vlans->get($w['vid'])?->id : null, 'observed_at' => now()];
            $wlan = $existing->get($w['id']);
            if (! $wlan) {
                $wlan = Wlan::create($values + ['customer_id' => $customerId, 'site_id' => $console->site_id, 'source' => self::SOURCE, 'external_id' => $w['id']]);
                JournalEntry::record($wlan, $customerId, self::SOURCE, 'wlan_discovered', __('WLAN „:ssid“ erkannt (:security_label)', ['ssid' => $wlan->ssid, 'security_label' => $wlan->securityLabel()]));
                $this->stats['wlans_created']++;
            } else {
                $before = $wlan->securityLabel();
                $wlan->fill($values);
                $securityChanged = $wlan->isDirty(['security', 'protocol', 'encryption']);
                $wlan->save();
                if ($securityChanged) {
                    JournalEntry::record($wlan, $customerId, self::SOURCE, 'wlan_security_changed', __('WLAN „:ssid“: :before → :security_label', ['ssid' => $wlan->ssid, 'before' => $before, 'security_label' => $wlan->securityLabel()]));
                }
            }
            $this->stats['wlans']++;
        }

        foreach ($existing->reject(fn (Wlan $w) => in_array($w->external_id, $seen, true)) as $gone) {
            JournalEntry::record($gone, $customerId, self::SOURCE, 'wlan_removed', __('WLAN „:ssid“ ist in UniFi nicht mehr vorhanden', ['ssid' => $gone->ssid]));
            $gone->delete();
            $this->stats['wlans_removed']++;
        }
    }
}
