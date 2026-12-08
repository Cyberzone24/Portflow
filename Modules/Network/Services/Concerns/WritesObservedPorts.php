<?php

namespace Modules\Network\Services\Concerns;

use Illuminate\Support\Collection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Support\PortNames;

/**
 * Gemeinsame Schreiblogik der Abgleiche (UniFi, SNMP) für Ist-Werte an Ports.
 * Erwartet die Konstante SOURCE und $this->stats['vlan_changes'] in der nutzenden Klasse.
 */
trait WritesObservedPorts
{
    protected function freePortName(Collection $ports, string $name): string
    {
        $taken = $ports->map(fn (DevicePort $p) => PortNames::matchKey($p->name))->all();
        $candidate = $name;
        for ($i = 2; in_array(PortNames::matchKey($candidate), $taken, true); $i++) {
            $candidate = "{$name} ({$i})";
        }

        return $candidate;
    }

    protected function syncPortVlans(Device $device, DevicePort $port, ?int $native, array $tagged, bool $adoptAsExpected): void
    {
        $desired = collect($tagged)->mapWithKeys(fn ($v) => [$v => true]);
        if ($native !== null) {
            $desired[$native] = false;
        }
        $desired = $desired->sortKeys();
        $current = $port->vlans->where('is_expected', false)->mapWithKeys(fn ($v) => [$v->vlan => $v->tagged])->sortKeys();

        if ($desired->all() !== $current->all()) {
            $port->vlans()->where('is_expected', false)->delete();
            foreach ($desired as $vlan => $isTagged) {
                $port->vlans()->create(['vlan' => $vlan, 'tagged' => $isTagged, 'is_expected' => false]);
            }
            if ($current->isNotEmpty()) {
                $this->stats['vlan_changes']++;
                JournalEntry::record($port, $device->customer_id, static::SOURCE, 'vlans_changed',
                    "{$device->name} · {$port->name}: VLANs ".$this->vlanLabel($current).' → '.$this->vlanLabel($desired),
                    ['old' => $current->all(), 'new' => $desired->all()]);
            }
        }

        if ($adoptAsExpected && ! $port->vlans->contains('is_expected', true)) {
            foreach ($desired as $vlan => $isTagged) {
                $port->vlans()->create(['vlan' => $vlan, 'tagged' => $isTagged, 'is_expected' => true]);
            }
        }
    }

    protected function vlanLabel(Collection $vlans): string
    {
        return $vlans->isEmpty() ? '–' : $vlans->map(fn ($tagged, $vlan) => $vlan.($tagged ? 't' : 'u'))->implode(', ');
    }
}
