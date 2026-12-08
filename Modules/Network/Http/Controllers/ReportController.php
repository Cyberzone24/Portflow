<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Mac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Services\CableTrace;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Support\PortNames;

/** Berichte über die Ist-Daten aus UniFi, SNMP und CLI (DEV reports.php) */
class ReportController extends Controller
{
    /**
     * Ungenutzte Ports: beobachtete Ports von Infrastrukturgeräten ohne Aktivität seit X Tagen (Grundlage für das Freigeben).
     * Nie aktive Ports zählen mit, sobald der Port mindestens einmal beobachtet wurde.
     */
    public function stalePorts(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $days = max(1, min((int) $request->query('days', (string) config('network.stale_after_days', 14)), 3650));
        $cutoff = now()->subDays($days)->toDateString();

        $ports = DevicePort::query()->whereNotNull('observed_at')
            ->whereHas('device', fn ($q) => $q->where('customer_id', $customer->id)->whereIn('type', config('network.infrastructure_types')))
            ->where(fn ($q) => $q->whereNull('last_active_on')->orWhere('last_active_on', '<', $cutoff))
            ->with('device:id,name,type,location_id', 'device.location:id,name')
            ->orderBy('device_id')->orderBy('sort')->orderBy('name')->limit(5000)->get();
        $connected = $this->connectedPortIds($ports->pluck('id'));

        return response()->json([
            'data' => $ports->map(fn (DevicePort $p) => [
                'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'status' => $p->status,
                'oper_status' => $p->oper_status, 'admin_status' => $p->admin_status,
                'last_active_on' => $p->last_active_on?->toDateString(), 'observed_at' => $p->observed_at?->toIso8601String(),
                'idle_days' => $p->last_active_on ? (int) $p->last_active_on->diffInDays(now()->startOfDay()) : null,
                'connected' => isset($connected[$p->id]),
                'device' => ['id' => $p->device->id, 'name' => $p->device->name, 'location' => $p->device->location?->name],
            ])->values(),
            'days' => $days,
        ]);
    }

    /** Clients je Port (MAC, IP, Hostname, VLAN) mit Suche */
    public function clients(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $q = trim((string) $request->query('q', ''));
        $query = DevicePortNode::query()
            ->join('device_ports', 'device_ports.id', '=', 'device_port_nodes.device_port_id')
            ->join('devices', 'devices.id', '=', 'device_ports.device_id')
            ->where('devices.customer_id', $customer->id)
            ->select('device_port_nodes.*', 'device_ports.name as port_name', 'devices.id as device_id', 'devices.name as device_name')
            ->when($request->query('source'), fn ($b, $s) => $b->where('device_port_nodes.source', $s))
            ->when($request->query('device_id'), fn ($b, $d) => $b->where('devices.id', $d));
        if ($q !== '') {
            $mac = Mac::normalize($q);
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($b) => $b->when($mac, fn ($b) => $b->orWhere('device_port_nodes.mac_address', $mac))
                ->orWhereRaw('lower(device_port_nodes.mac_address) like ?', [$like])
                ->orWhere('device_port_nodes.ip', 'like', $q.'%')
                ->orWhereRaw('lower(device_port_nodes.hostname) like ?', [$like])
                ->orWhereRaw('lower(devices.name) like ?', [$like])
                ->when(ctype_digit($q), fn ($b) => $b->orWhere('device_port_nodes.vlan', (int) $q)));
        }
        $page = $query->orderBy('devices.name')->orderBy('device_ports.sort')->orderBy('device_port_nodes.mac_address')
            ->paginate(min((int) $request->query('per_page', 50), 200));

        return response()->json([
            'data' => collect($page->items())->map(fn ($n) => [
                'id' => $n->id, 'mac_address' => $n->mac_address, 'ip' => $n->ip, 'hostname' => $n->hostname, 'vlan' => $n->vlan, 'source' => $n->source,
                'first_seen_at' => $n->first_seen_at?->toIso8601String(), 'last_seen_at' => $n->last_seen_at?->toIso8601String(),
                'port' => ['id' => $n->device_port_id, 'name' => $n->port_name], 'device' => ['id' => $n->device_id, 'name' => $n->device_name],
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * LLDP-Topologie: Nachbarschaften mit aufgelöstem Gegenüber (Gerät über MAC, Management-IP oder Namen, Port über den Namen)
     * und Abgleich mit den dokumentierten Verbindungen.
     */
    public function topology(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $neighbors = DevicePortNeighbor::query()
            ->whereHas('port.device', fn ($q) => $q->where('customer_id', $customer->id))
            ->with('port:id,device_id,name', 'port.device:id,name,type')->get();
        $devices = Device::query()->where('customer_id', $customer->id)->with('ports:id,device_id,name,observed_name')->get();
        $byMac = $devices->filter(fn ($d) => $d->mac_address)->keyBy('mac_address');
        $byExternal = $devices->filter(fn ($d) => $d->external_id)->keyBy(fn ($d) => Mac::normalize($d->external_id) ?? $d->external_id);
        $byIp = $devices->filter(fn ($d) => $d->mgmt_ip)->keyBy('mgmt_ip');
        $byName = $devices->groupBy(fn ($d) => mb_strtolower($d->name))->filter(fn (Collection $g) => $g->count() === 1)->map->first();

        $trace = new CableTrace(NetworkGraph::forCustomer($customer->id));
        $endpoints = fn (string $portId) => collect($trace->fromPort($portId)['branches'])->map(fn ($b) => CableTrace::endpoint($b)['id'] ?? null)->filter()->values()->all();

        $rows = $neighbors->map(function (DevicePortNeighbor $n) use ($byMac, $byExternal, $byIp, $byName, $endpoints) {
            $chassisMac = Mac::normalize($n->remote_chassis_id);
            $remote = ($chassisMac ? ($byMac->get($chassisMac) ?? $byExternal->get($chassisMac)) : null)
                ?? ($n->remote_mgmt_ip ? $byIp->get($n->remote_mgmt_ip) : null)
                ?? ($n->remote_sys_name ? $byName->get(mb_strtolower(preg_replace('/\..*$/', '', $n->remote_sys_name))) ?? $byName->get(mb_strtolower($n->remote_sys_name)) : null);
            $remotePort = null;
            if ($remote) {
                $keys = array_filter([PortNames::matchKey((string) $n->remote_port_id), PortNames::matchKey((string) $n->remote_port_desc)]);
                $remotePort = $remote->ports->first(fn ($p) => in_array(PortNames::matchKey($p->name), $keys, true)
                    || ($p->observed_name && in_array(PortNames::matchKey($p->observed_name), $keys, true)));
            }
            // Dokumentiert: Kabelverfolgung (auch über Patchfelder) endet am gemeldeten Gegenüber
            $ends = $endpoints($n->device_port_id);
            $state = match (true) {
                $remotePort && in_array($remotePort->id, $ends, true) => 'documented',
                ! $remote => 'unknown_device',
                $ends !== [] => 'mismatch',
                default => 'undocumented',
            };

            return [
                'id' => $n->id, 'source' => $n->source, 'state' => $state, 'last_seen_at' => $n->last_seen_at?->toIso8601String(),
                'local' => ['device' => $n->port->device->only(['id', 'name', 'type']), 'port' => ['id' => $n->port->id, 'name' => $n->port->name]],
                'remote' => [
                    'sys_name' => $n->remote_sys_name, 'chassis_id' => $n->remote_chassis_id, 'port_id' => $n->remote_port_id,
                    'port_desc' => $n->remote_port_desc, 'mgmt_ip' => $n->remote_mgmt_ip,
                    'device' => $remote?->only(['id', 'name', 'type']), 'port' => $remotePort ? ['id' => $remotePort->id, 'name' => $remotePort->name] : null,
                ],
            ];
        })->sortBy(fn ($r) => [mb_strtolower($r['local']['device']['name']), $r['local']['port']['name']])->values();

        return response()->json(['data' => $rows]);
    }

    /** @return array<string, true> */
    private function connectedPortIds(Collection $ids): array
    {
        $result = [];
        foreach ($ids->chunk(500) as $chunk) {
            foreach (Connection::query()->where(fn ($q) => $q->whereIn('port_a_id', $chunk)->orWhereIn('port_b_id', $chunk))->get(['port_a_id', 'port_b_id']) as $c) {
                $result[$c->port_a_id] = true;
                $result[$c->port_b_id] = true;
            }
        }

        return $result;
    }
}
