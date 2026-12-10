<?php

namespace Modules\Network\Services;

use App\Support\Mac;
use Illuminate\Support\Collection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Support\PortNames;

/** LLDP-Gegenüber auflösen: Gerät über Chassis-MAC, Management-IP oder eindeutigen Namen, Port über den (beobachteten) Namen */
class NeighborResolver
{
    private Collection $byMac;

    private Collection $byExternal;

    private Collection $byIp;

    private Collection $byName;

    /**
     * @param  Collection<int, Device>  $devices
     * @param  Collection<string, Collection<int, DevicePort>>  $portsByDevice
     */
    public function __construct(Collection $devices, private Collection $portsByDevice)
    {
        $this->byMac = $devices->filter(fn ($d) => $d->mac_address)->keyBy('mac_address');
        $this->byExternal = $devices->filter(fn ($d) => $d->external_id)->keyBy(fn ($d) => Mac::normalize($d->external_id) ?? $d->external_id);
        $this->byIp = $devices->filter(fn ($d) => $d->mgmt_ip)->keyBy('mgmt_ip');
        $this->byName = $devices->groupBy(fn ($d) => mb_strtolower($d->name))->filter(fn (Collection $g) => $g->count() === 1)->map->first();
    }

    public static function forGraph(NetworkGraph $graph): self
    {
        return new self(collect($graph->devices), collect($graph->ports)->groupBy('device_id'));
    }

    /** @return array{0: ?Device, 1: ?DevicePort} */
    public function resolve(DevicePortNeighbor $n): array
    {
        $chassisMac = Mac::normalize($n->remote_chassis_id);
        $remote = ($chassisMac ? ($this->byMac->get($chassisMac) ?? $this->byExternal->get($chassisMac)) : null)
            ?? ($n->remote_mgmt_ip ? $this->byIp->get($n->remote_mgmt_ip) : null)
            ?? ($n->remote_sys_name ? $this->byName->get(mb_strtolower(preg_replace('/\..*$/', '', $n->remote_sys_name))) ?? $this->byName->get(mb_strtolower($n->remote_sys_name)) : null);
        if (! $remote) {
            return [null, null];
        }
        $keys = array_filter([PortNames::matchKey((string) $n->remote_port_id), PortNames::matchKey((string) $n->remote_port_desc)]);
        $port = ($this->portsByDevice->get($remote->id) ?? collect())->first(fn ($p) => in_array(PortNames::matchKey($p->name), $keys, true)
            || ($p->observed_name && in_array(PortNames::matchKey($p->observed_name), $keys, true)));

        return [$remote, $port];
    }
}
