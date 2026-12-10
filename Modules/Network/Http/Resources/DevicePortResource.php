<?php

namespace Modules\Network\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DevicePortResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vlans = fn (bool $expected) => $this->vlans->where('is_expected', $expected)->values()->map(fn ($v) => ['vlan' => $v->vlan, 'tagged' => $v->tagged]);

        return [
            'id' => $this->id,
            'device_id' => $this->device_id,
            'name' => $this->name,
            'sort' => $this->sort,
            'type' => $this->type,
            'status' => $this->status,
            'coupling' => $this->coupling,
            'poe' => $this->poe,
            'description' => $this->description,
            // Eigene Felder (#59): immer ein Objekt, auch wenn leer
            'custom' => (object) ($this->custom ?? []),
            'expected' => [
                'speed' => $this->expected_speed,
                'ip' => $this->expected_ip,
                'hostname' => $this->expected_hostname,
                'dhcp' => $this->expected_dhcp,
                'vlans' => $this->whenLoaded('vlans', fn () => $vlans(true)),
            ],
            'observed' => [
                'name' => $this->observed_name,
                'mac_address' => $this->mac_address,
                'speed' => $this->speed,
                'ip' => $this->ip,
                'hostname' => $this->hostname,
                'dhcp' => $this->dhcp,
                'oper_status' => $this->oper_status,
                'admin_status' => $this->admin_status,
                'poe_power_w' => $this->poe_power_w,
                'poe_status' => $this->poe_status,
                'last_active_on' => $this->last_active_on?->toDateString(),
                'observed_at' => $this->observed_at?->toIso8601String(),
                'external_id' => $this->external_id, // ifIndex (SNMP) bzw. Portnummer (UniFi)
                'vlans' => $this->whenLoaded('vlans', fn () => $vlans(false)),
            ],
            'neighbors' => $this->whenLoaded('neighbors', fn () => $this->neighbors->map(fn ($n) => [
                'sys_name' => $n->remote_sys_name, 'chassis_id' => $n->remote_chassis_id, 'port_id' => $n->remote_port_id,
                'port_desc' => $n->remote_port_desc, 'mgmt_ip' => $n->remote_mgmt_ip, 'source' => $n->source,
                'last_seen_at' => $n->last_seen_at?->toIso8601String(),
            ])),
            'nodes' => $this->whenLoaded('nodes', fn () => $this->nodes->map(fn ($n) => [
                'mac_address' => $n->mac_address, 'ip' => $n->ip, 'hostname' => $n->hostname, 'vlan' => $n->vlan,
                'source' => $n->source, 'last_seen_at' => $n->last_seen_at?->toIso8601String(),
            ])),
            'connection_count' => $this->when(isset($this->connection_count), fn () => $this->connection_count),
        ];
    }
}
