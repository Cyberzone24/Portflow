<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Mac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\Location;

/**
 * Globale Suche (#51): Geräte, Ports, MAC, IP, Kabel, Orte und beobachtete Clients – nur in
 * Kunden, die der Benutzer sieht.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'customer_id' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $user = $request->user();
        $limit = $data['limit'] ?? 15;
        $customers = Customer::query()->visibleTo($user)->when($data['customer_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->pluck('name', 'id');
        $ids = $customers->keys()->all() ?: ['-'];
        $term = trim($data['q']);
        $like = '%'.mb_strtolower($term).'%';
        $mac = Mac::normalize($term);
        $macLike = '%'.mb_strtoupper(preg_replace('/[^0-9a-f]/i', '', $term)).'%';
        $macExpr = "UPPER(REPLACE(COALESCE(%s, ''), ':', ''))";

        $customerOf = fn ($id) => ['id' => $id, 'name' => $customers[$id] ?? null];

        $devices = Device::query()->whereIn('customer_id', $ids)->search($term)->with('location')->limit($limit)->get()
            ->map(fn (Device $d) => ['kind' => 'device', 'id' => $d->id, 'title' => $d->name, 'subtitle' => trim(($d->model ?? $d->type).' · '.($d->location?->path() ?? __('ohne Ort')), ' ·'), 'customer' => $customerOf($d->customer_id)]);

        $ports = DevicePort::query()->with('device')
            ->whereHas('device', fn ($q) => $q->whereIn('customer_id', $ids))
            ->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('COALESCE(ip, \'\') LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(hostname, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(CAST(custom AS TEXT), \'\')) LIKE ?', [$like])
                ->when(strlen(preg_replace('/[^0-9a-f]/i', '', $term)) >= 4, fn ($w) => $w->orWhereRaw(sprintf($macExpr, 'mac_address').' LIKE ?', [$macLike])))
            ->limit($limit)->get()
            ->map(fn (DevicePort $p) => ['kind' => 'port', 'id' => $p->id, 'device_id' => $p->device_id, 'title' => $p->device->name.' · '.$p->name, 'subtitle' => implode(' · ', array_filter([$p->mac_address, $p->ip, $p->hostname])), 'customer' => $customerOf($p->device->customer_id)]);

        $nodes = DevicePortNode::query()->with('port.device')
            ->whereHas('port.device', fn ($q) => $q->whereIn('customer_id', $ids))
            ->where(fn ($q) => $q->when($mac, fn ($w) => $w->where('mac_address', $mac), fn ($w) => $w->whereRaw(sprintf($macExpr, 'mac_address').' LIKE ?', [$macLike]))
                ->orWhereRaw('COALESCE(ip, \'\') LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(hostname, \'\')) LIKE ?', [$like]))
            ->orderByDesc('last_seen_at')->limit($limit)->get()
            ->map(fn (DevicePortNode $n) => ['kind' => 'client', 'id' => $n->id, 'port_id' => $n->device_port_id, 'device_id' => $n->port->device_id, 'title' => $n->hostname ?: $n->mac_address, 'subtitle' => 'gesehen an '.$n->port->device->name.' · '.$n->port->name.' ('.$n->mac_address.($n->ip ? ', '.$n->ip : '').')', 'customer' => $customerOf($n->port->device->customer_id)]);

        $cables = Connection::query()->whereIn('customer_id', $ids)->where(fn ($q) => $q->whereRaw('LOWER(COALESCE(cable_name, \'\')) LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(CAST(custom AS TEXT), \'\')) LIKE ?', [$like]))->limit($limit)->get()
            ->map(fn (Connection $c) => ['kind' => 'connection', 'id' => $c->id, 'title' => $c->cable_name ?: 'Verbindung', 'subtitle' => $c->cable_type, 'customer' => $customerOf($c->customer_id)]);

        $locations = Location::query()->whereIn('customer_id', $ids)->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(CAST(custom AS TEXT), \'\')) LIKE ?', [$like]))->limit($limit)->get()
            ->map(fn (Location $l) => ['kind' => 'location', 'id' => $l->id, 'title' => $l->name, 'subtitle' => __(Location::TYPES[$l->type]).' · '.$l->path(), 'customer' => $customerOf($l->customer_id)]);

        return response()->json(['data' => [...$devices, ...$ports, ...$nodes, ...$cables, ...$locations]]);
    }
}
