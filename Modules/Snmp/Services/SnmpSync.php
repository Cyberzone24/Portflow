<?php

namespace Modules\Snmp\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Services\Concerns\WritesObservedPorts;
use Modules\Network\Support\PortNames;
use Modules\Snmp\Models\SnmpTarget;

/**
 * SNMP-Snapshot (siehe SnmpParser) in die Doku schreiben: ausschließlich Ist-Werte.
 *
 * - Stack: Interfaces „X/0/n“ gehen an das Gerät derselben Stack-Gruppe mit stack_unit X (bzw. X+1 bei Zählung ab 0).
 * - Ports: Zuordnung über den Namen (Kurz- und Langform, „GE0/0/1“ = „GigabitEthernet0/0/1“), sonst über den ifIndex.
 *   Hat ein Gerät noch keine Ports, werden die physischen Interfaces als Ports angelegt; sonst landen
 *   Interfaces ohne Port im Bericht „Unbekannte Interfaces“.
 * - Aktivität („heute genutzt“): Port oben oder Oktett-Zähler seit der letzten Abfrage verändert.
 * - MAC-Tabelle als Client-Sichtungen (ohne Uplinks: Ports mit LLDP-Nachbar oder vielen MACs), IP aus den ARP-Tabellen
 *   aller SNMP-Geräte des Kunden.
 */
class SnmpSync
{
    use WritesObservedPorts;

    public const SOURCE = 'snmp';

    /** Enterprise-Nummer aus sysObjectID → Hersteller (nur zum Füllen eines leeren Felds) */
    private const VENDORS = [
        9 => 'Cisco', 11 => 'HPE', 171 => 'D-Link', 674 => 'Dell', 890 => 'Zyxel', 1916 => 'Extreme Networks', 1991 => 'Brocade',
        2011 => 'Huawei', 2356 => 'LANCOM', 2636 => 'Juniper', 4413 => 'Ubiquiti', 4526 => 'Netgear', 6486 => 'Nokia', 11863 => 'TP-Link',
        12356 => 'Fortinet', 14823 => 'Aruba', 14988 => 'MikroTik', 25506 => 'H3C', 30065 => 'Arista', 41112 => 'Ubiquiti', 47196 => 'Aruba',
    ];

    private const ABBREVIATIONS = [
        '/^(hundredgigabitethernet|hundredgige|100ge)(?=\d)/' => 'hu',
        '/^(fortygigabitethernet|fortygige|40ge)(?=\d)/' => 'fo',
        '/^(twentyfivegigabitethernet|twentyfivegige|25ge)(?=\d)/' => 'twe',
        '/^(tengigabitethernet|tengige|xgigabitethernet|xge|10ge|te)(?=\d)/' => 'te',
        '/^(gigabitethernet|gige|gi|ge)(?=\d)/' => 'ge',
        '/^(fastethernet|fa|fe)(?=\d)/' => 'fe',
        '/^(ethernet|eth|et)(?=\d)/' => 'eth',
        '/^port(?=\d)/' => '',
    ];

    protected array $stats = [];

    /** Vergleichsschlüssel für Interface- und Portnamen */
    public static function key(?string $name): string
    {
        $key = PortNames::matchKey((string) $name);
        foreach (self::ABBREVIATIONS as $pattern => $short) {
            $key = preg_replace($pattern, $short, $key, 1, $count) ?? $key;
            if ($count) {
                break;
            }
        }

        return $key;
    }

    public function apply(SnmpTarget $target, array $snap, array $warnings = []): array
    {
        $device = $target->device;
        $now = now();
        $interfaces = $snap['interfaces'] ?? [];
        $this->stats = [
            'interfaces' => count($interfaces), 'ports' => 0, 'ports_created' => 0, 'unknown_interfaces' => 0, 'vlan_changes' => 0,
            'neighbors' => 0, 'clients' => 0, 'uplink_ports' => 0, 'poe_ports' => 0, 'members' => 0,
        ];
        $previous = $target->counters ?? [];
        $counters = [];
        $summary = [];

        DB::transaction(function () use ($target, $device, $snap, $interfaces, $now, $previous, &$counters, &$summary, &$warnings) {
            $members = $this->members($device);
            $this->stats['members'] = count($members);
            $units = array_filter(array_map(fn ($i) => in_array($i['class'], ['physical', 'mgmt'], true) ? $i['unit'] : null, $interfaces), fn ($u) => $u !== null);
            $offset = $units && min($units) === 0 ? 1 : 0;
            $this->syncDevices($device, $members, $snap);

            $ports = [];
            $hadPorts = [];
            foreach ($members as $member) {
                $ports[$member->id] = $member->ports()->with('vlans')->get();
                $hadPorts[$member->id] = $ports[$member->id]->isNotEmpty();
            }
            $used = [];
            $portByIf = [];
            $deviceByIf = [];
            $missingUnits = [];

            foreach ($interfaces as $if) {
                $idx = (int) $if['index'];
                if ($if['octets'] !== null) {
                    $counters[$idx] = $if['octets'];
                }
                $member = $this->memberFor($device, $members, $if, $offset);
                $port = null;
                if ($member) {
                    $port = $this->matchPort($ports[$member->id], $if, $used);
                    if (! $port && in_array($if['class'], ['physical', 'mgmt'], true) && ! $hadPorts[$member->id]) {
                        $port = $this->createPort($member, $ports[$member->id], $if, $snap);
                    }
                } elseif ($if['unit'] !== null) {
                    $missingUnits[$if['unit'] + $offset] = true;
                }

                $summary[] = array_filter([
                    'index' => $idx, 'name' => $if['name'], 'descr' => $if['descr'] !== $if['name'] ? $if['descr'] : null, 'alias' => $if['alias'],
                    'class' => $if['class'], 'oper' => $if['oper'], 'admin' => $if['admin'], 'speed' => $if['speed'],
                    'port_id' => $port?->id, 'device_id' => $port ? $port->device_id : $member?->id,
                ], fn ($v) => $v !== null);
                if (! $port) {
                    $this->stats['unknown_interfaces'] += in_array($if['class'], ['physical', 'mgmt'], true) ? 1 : 0;

                    continue;
                }
                $used[$port->id] = true;
                $this->writePort($member, $port, $if, $snap, $previous, $now);
                $portByIf[$idx] = $port;
                $deviceByIf[$idx] = $member;
            }
            foreach (array_keys($missingUnits) as $unit) {
                $warnings[] = __('Stack-Mitglied :unit ist nicht dokumentiert (Gerät mit Stack-Gruppe „:stack_group“ und Stack-Unit :unit anlegen).', ['unit' => $unit, 'stack_group' => $device->stack_group]);
            }

            $uplinks = $this->syncNeighbors($members, $snap['neighbors'] ?? [], $portByIf, $now);
            $this->syncNodes($target, $snap, $portByIf, $uplinks, $now);
        });

        $target->forceFill([
            'counters' => $counters ?: null,
            'snapshot' => [
                'system' => $snap['system'] ?? null,
                'interfaces' => $summary,
                'arp' => $snap['arp'] ?? [],
                'vlan_names' => $snap['vlan_names'] ?? [],
                'warnings' => array_values(array_unique($warnings)),
                'polled_at' => $now->toIso8601String(),
            ],
        ])->save();

        return $this->stats + ['warnings' => count($warnings)];
    }

    // ---------------------------------------------------------------- Geräte und Stack

    /** @return array<int|string, Device> stack_unit → Gerät; ohne Stack nur das Gerät selbst (Schlüssel 0) */
    private function members(Device $device): array
    {
        if (! $device->stack_group) {
            return [0 => $device];
        }
        $members = Device::query()->where('customer_id', $device->customer_id)->where('stack_group', $device->stack_group)
            ->whereNotNull('stack_unit')->orderBy('stack_unit')->get()->keyBy('stack_unit')->all();
        if (! in_array($device->id, array_map(fn ($d) => $d->id, $members), true)) {
            $members[$device->stack_unit ?? 1] ??= $device;
        }

        return $members;
    }

    private function memberFor(Device $device, array $members, array $if, int $offset): ?Device
    {
        if (! $device->stack_group || $if['unit'] === null) {
            return $device;
        }

        return $members[$if['unit'] + $offset] ?? null;
    }

    private function syncDevices(Device $device, array $members, array $snap): void
    {
        $chassis = array_values($snap['chassis'] ?? []);
        $vendor = null;
        if (preg_match('/^1\.3\.6\.1\.4\.1\.(\d+)/', (string) ($snap['system']['object_id'] ?? ''), $m)) {
            $vendor = self::VENDORS[(int) $m[1]] ?? null;
        }
        $stacked = (bool) $device->stack_group;

        foreach ($members as $unit => $member) {
            // Chassis in Index-Reihenfolge = Stack-Mitglied 1, 2, …
            $c = $stacked ? ($chassis[$unit - 1] ?? null) : ($chassis[0] ?? null);
            $firmware = $c['firmware'] ?? null;
            $old = $member->firmware;
            $member->fill(array_filter([
                'manufacturer' => $member->manufacturer ?: $vendor,
                'model' => $member->model ?: ($c['model'] ?? null),
                'serial' => $member->serial ?: ($c['serial'] ?? null),
                'firmware' => $firmware,
            ], fn ($v) => $v !== null) + ['last_observed_at' => now()])->save();
            if ($firmware && $old && $old !== $firmware) {
                JournalEntry::record($member, $member->customer_id, self::SOURCE, 'firmware_changed', __('Firmware: :old → :firmware', ['old' => $old, 'firmware' => $firmware]), ['old' => $old, 'new' => $firmware]);
            }
        }
    }

    // ---------------------------------------------------------------- Ports

    private function matchPort(Collection $ports, array $if, array $used): ?DevicePort
    {
        $keys = array_values(array_filter(array_unique([self::key($if['name']), self::key($if['descr'])])));
        $free = $ports->reject(fn (DevicePort $p) => isset($used[$p->id]));

        return $free->first(fn (DevicePort $p) => in_array(self::key($p->name), $keys, true))
            ?? $free->first(fn (DevicePort $p) => $p->external_id === 'snmp:'.$if['index']);
    }

    private function createPort(Device $member, Collection $ports, array $if, array $snap): DevicePort
    {
        $name = ctype_digit($if['name']) ? __('Port :name', ['name' => $if['name']]) : $if['name'];
        $short = self::key($if['name']);
        $type = match (true) {
            $if['class'] === 'mgmt' => 'mgmt',
            preg_match('/^(fo|hu)\d/', $short) === 1 || ($if['speed'] ?? 0) >= 40000 => 'qsfp',
            preg_match('/^(te|twe)\d/', $short) === 1 || ($if['speed'] ?? 0) >= 10000 => 'sfp',
            default => 'rj45',
        };
        $port = $member->ports()->create([
            'name' => $this->freePortName($ports, $name),
            'sort' => $ports->count() + 1,
            'type' => $type,
            'poe' => isset($snap['poe'][$if['index']]),
        ]);
        $port->setRelation('vlans', collect());
        $ports->push($port);
        $this->stats['ports_created']++;

        return $port;
    }

    private function writePort(Device $member, DevicePort $port, array $if, array $snap, array $previous, $now): void
    {
        $idx = (int) $if['index'];
        $up = $if['oper'] === 'up';
        $changed = $if['octets'] !== null && isset($previous[$idx]) && (int) $previous[$idx] !== (int) $if['octets'];
        $created = $port->wasRecentlyCreated;

        $port->fill(array_filter([
            'external_id' => 'snmp:'.$idx,
            'observed_name' => $if['name'],
            'oper_status' => in_array($if['oper'], ['up', 'down'], true) ? $if['oper'] : ($if['oper'] ? 'down' : null),
            'admin_status' => in_array($if['admin'], ['up', 'down'], true) ? $if['admin'] : null,
            'mac_address' => $if['mac'],
            'ip' => $if['ips'][0] ?? null,
        ], fn ($v) => $v !== null) + [
            'speed' => $up ? $if['speed'] : null,
            'observed_at' => $now,
        ]);
        if (array_key_exists('poe', $snap) && $snap['poe'] !== []) {
            $port->poe_status = $snap['poe'][$idx] ?? null;
            $this->stats['poe_ports'] += $port->poe_status === 'delivering' ? 1 : 0;
        }
        if ($up || $changed) {
            $port->last_active_on = $now->toDateString();
        }
        $port->save();
        $this->stats['ports']++;

        if (isset($snap['vlans'][$idx])) {
            $v = $snap['vlans'][$idx];
            $this->syncPortVlans($member, $port, $v['native'], $v['tagged'], $created);
        }
    }

    // ---------------------------------------------------------------- Nachbarn und Clients

    /** @return array<string, true> Port-IDs mit LLDP-Nachbar (Uplinks) */
    private function syncNeighbors(array $members, array $neighbors, array $portByIf, $now): array
    {
        $seen = [];
        $uplinks = [];
        foreach ($neighbors as $n) {
            $port = $portByIf[$n['if_index']] ?? null;
            if (! $port) {
                continue;
            }
            $neighbor = DevicePortNeighbor::query()->firstOrNew([
                'device_port_id' => $port->id, 'remote_chassis_id' => mb_substr($n['chassis_id'], 0, 255), 'remote_port_id' => mb_substr((string) $n['port_id'], 0, 255),
            ]);
            if (! $neighbor->exists) {
                $neighbor->fill(['source' => self::SOURCE, 'first_seen_at' => $now]);
            }
            $neighbor->fill(array_filter([
                'remote_sys_name' => $n['sys_name'], 'remote_port_desc' => $n['port_desc'], 'remote_mgmt_ip' => $n['mgmt_ip'],
            ], fn ($v) => $v !== null) + ['last_seen_at' => $now])->save();
            $seen[] = $neighbor->id;
            $uplinks[$port->id] = true;
            $this->stats['neighbors']++;
        }

        // Nicht mehr gemeldete SNMP-Nachbarn entfernen (UniFi- und CLI-Einträge bleiben)
        DevicePortNeighbor::query()->where('source', self::SOURCE)
            ->whereIn('device_port_id', DevicePort::query()->whereIn('device_id', array_map(fn ($d) => $d->id, $members))->select('id'))
            ->whereNotIn('id', $seen)->delete();

        return $uplinks;
    }

    private function syncNodes(SnmpTarget $target, array $snap, array $portByIf, array $uplinks, $now): void
    {
        $fdb = collect($snap['fdb'] ?? [])->groupBy('if_index');
        if ($fdb->isEmpty()) {
            return;
        }
        // ARP: eigene Tabelle zuerst, dann die der übrigen SNMP-Geräte des Kunden (Router/Core)
        $arp = [];
        foreach (SnmpTarget::query()->where('customer_id', $target->customer_id)->whereKeyNot($target->id)->whereNotNull('snapshot')->get() as $other) {
            $arp += array_flip(array_reverse((array) ($other->snapshot['arp'] ?? [])));
        }
        $arp = array_flip(array_reverse((array) ($snap['arp'] ?? []))) + $arp; // MAC → IP
        $threshold = (int) config('snmp.uplink_mac_threshold', 16);

        foreach ($fdb as $ifIndex => $entries) {
            $port = $portByIf[$ifIndex] ?? null;
            if (! $port) {
                continue;
            }
            if (isset($uplinks[$port->id]) || $entries->count() > $threshold) {
                $this->stats['uplink_ports']++;

                continue;
            }
            foreach ($entries as $e) {
                $node = DevicePortNode::query()->firstOrNew(['device_port_id' => $port->id, 'mac_address' => $e['mac']]);
                if (! $node->exists) {
                    $node->fill(['source' => self::SOURCE, 'first_seen_at' => $now]);
                }
                $node->fill(array_filter(['ip' => $arp[$e['mac']] ?? null, 'vlan' => $e['vlan']], fn ($v) => $v !== null) + ['last_seen_at' => $now])->save();
                $this->stats['clients']++;
            }
        }

        DevicePortNode::query()->where('source', self::SOURCE)->whereIn('device_port_id', collect($portByIf)->pluck('id'))
            ->where('last_seen_at', '<', $now->copy()->subDays((int) config('snmp.node_retention_days', 90)))->delete();
    }
}
