<?php

namespace Modules\Security\Checks;

use App\Support\Mac;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\Wlan;
use Modules\Sensors\Models\ScanHost;
use Modules\Sensors\Models\VulnObservation;

/** Daten eines Kunden für die Regeln, je Lauf einmal geladen */
class CheckContext
{
    private array $cache = [];

    public function __construct(public readonly Customer $customer) {}

    /** @return Collection<int, Device> */
    public function devices(): Collection
    {
        return $this->cache['devices'] ??= Device::query()->where('customer_id', $this->customer->id)->get();
    }

    /** @return Collection<int, Device> */
    public function infrastructure(): Collection
    {
        return $this->devices()->filter(fn (Device $d) => $d->isInfrastructure())->values();
    }

    /** Ports der Infrastrukturgeräte inkl. Ist-VLANs */
    public function infrastructurePorts(): Collection
    {
        return $this->cache['infra_ports'] ??= DevicePort::query()
            ->whereIn('device_id', $this->infrastructure()->pluck('id'))
            ->with('vlans')->orderBy('sort')->orderBy('name')->get();
    }

    /** IDs aller Ports mit dokumentierter Verbindung (Ist oder Soll) */
    public function connectedPortIds(): array
    {
        return $this->cache['connected'] ??= Connection::query()->where('customer_id', $this->customer->id)
            ->get(['port_a_id', 'port_b_id', 'expected_port_a_id', 'expected_port_b_id'])
            ->flatMap(fn ($c) => [$c->port_a_id, $c->port_b_id, $c->expected_port_a_id, $c->expected_port_b_id])
            ->filter()->unique()->flip()->all();
    }

    /** Beobachtete Clients (am Port gesehene MACs) des Kunden */
    public function nodes(): Collection
    {
        return $this->cache['nodes'] ??= DevicePortNode::query()
            ->join('device_ports', 'device_ports.id', '=', 'device_port_nodes.device_port_id')
            ->join('devices', 'devices.id', '=', 'device_ports.device_id')
            ->where('devices.customer_id', $this->customer->id)
            ->get(['device_port_nodes.*', 'device_ports.name as port_name', 'devices.id as device_id', 'devices.name as device_name', 'devices.site_id as site_id']);
    }

    public function ipRanges(): Collection
    {
        return $this->cache['ranges'] ??= IpRange::query()->where('customer_id', $this->customer->id)->with('vlan')->get();
    }

    public function wlans(): Collection
    {
        return $this->cache['wlans'] ??= Wlan::query()->where('customer_id', $this->customer->id)->with('vlan')->get();
    }

    /** MACs, die als Soll bekannt sind: Portflow-Geräte und -Ports sowie Cybertools-Inventar des Kunden */
    public function knownMacs(): array
    {
        if (! isset($this->cache['known_macs'])) {
            $macs = $this->devices()->pluck('mac_address')
                ->merge(DevicePort::query()->whereIn('device_id', $this->devices()->pluck('id'))->whereNotNull('mac_address')->pluck('mac_address'))
                ->merge(DB::table('cybertools_device_macs')
                    ->join('cybertools_devices', 'cybertools_devices.id', '=', 'cybertools_device_macs.cybertools_device_id')
                    ->where('cybertools_devices.customer_id', $this->customer->id)
                    ->whereNull('cybertools_devices.deleted_at')
                    ->pluck('cybertools_device_macs.mac'));
            $this->cache['known_macs'] = $macs->map(fn ($m) => Mac::normalize($m))->filter()->flip()->all();
        }

        return $this->cache['known_macs'];
    }

    /** Discovery-Ergebnisse (letzte Sichtung innerhalb von $days Tagen) */
    public function scanHosts(int $days = 14): Collection
    {
        return $this->cache['scan_hosts'][$days] ??= ScanHost::query()->where('customer_id', $this->customer->id)
            ->where('last_seen_at', '>=', now()->subDays($days))->orderBy('ip')->get();
    }

    /** Alle Scan-Hosts des Kunden nach IP (ohne Altersgrenze, für Bezeichnungen) */
    public function scanHostsByIp(): Collection
    {
        return $this->cache['scan_hosts_by_ip'] ??= ScanHost::query()->where('customer_id', $this->customer->id)->get()->keyBy('ip');
    }

    /** Stand des letzten Schwachstellen-Scans: cpe (Softwareversionen) oder nuclei (Treffer) */
    public function vulnObservations(string $kind): Collection
    {
        return $this->cache['vuln'][$kind] ??= VulnObservation::query()->where('customer_id', $this->customer->id)->where('kind', $kind)
            ->orderBy('ip')->orderBy('port')->get();
    }

    /** VLAN-IDs der Gast-WLANs (dort sind fremde Geräte normal) */
    public function guestVids(): array
    {
        return $this->wlans()->where('is_guest', true)->map(fn (Wlan $w) => $w->vlan?->vid)->filter()->unique()->values()->all();
    }
}
