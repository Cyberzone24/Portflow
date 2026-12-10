<?php

namespace Modules\Network\Services;

use Modules\Network\Models\DevicePort;
use Modules\Network\Support\PortNames;

/**
 * Drift = Ist ≠ Soll je Port (DEV View device_port_drift, docs/analyse/03 § 3.5).
 *
 * Bewusste Abweichungen von DEV gegen Rauschen:
 * - Wertvergleiche (Speed, VLAN, IP, Hostname, DHCP) nur bei Ports, die beobachtet wurden
 * - VLAN-Drift nur, wenn am Port ein Soll-VLAN gepflegt ist (DEV: auch bei leerem Soll)
 * - oper-down nur bei Ports mit Soll oder Verbindung (DEV: jeder abgeschaltete Port)
 * - Nachbarvergleich gegen den Endpunkt hinter Patchpanels (DEV: direkte Verbindung, also immer das Patchpanel)
 * - neighbor-missing nur, wenn der Endpunkt Infrastruktur ist (Endgeräte senden oft kein LLDP)
 * - missing-scan-state als Hinweis (info), nur bei Infrastruktur
 */
class DriftDetector
{
    public const CLASSES = [
        'speed-mismatch' => 'warn', 'name-mismatch' => 'info', 'pvid-mismatch' => 'warn', 'tagged-vlan-mismatch' => 'warn',
        'ip-missing' => 'warn', 'ip-mismatch' => 'warn', 'hostname-mismatch' => 'info', 'dhcp-mismatch' => 'info',
        'oper-down' => 'warn', 'orphaned-port' => 'warn', 'missing-scan-state' => 'info',
        'neighbor-mismatch' => 'warn', 'unexpected-neighbor' => 'info', 'neighbor-missing' => 'warn',
    ];

    /** Klassen, bei denen „Soll übernehmen“ (Ist → Soll) möglich ist */
    public const ACCEPTABLE = ['speed-mismatch', 'name-mismatch', 'pvid-mismatch', 'tagged-vlan-mismatch', 'ip-missing', 'ip-mismatch', 'hostname-mismatch', 'dhcp-mismatch'];

    public function __construct(private NetworkGraph $graph) {}

    /** @return list<array> */
    public function detect(?string $deviceId = null): array
    {
        $trace = new CableTrace($this->graph);
        $knownNames = [];
        foreach ($this->graph->devices as $d) {
            $knownNames[mb_strtolower($d->name)] = true;
        }

        $items = [];
        foreach ($this->graph->ports as $port) {
            if ($deviceId && $port->device_id !== $deviceId) {
                continue;
            }
            $device = $port->device;
            $observed = $port->observed_at !== null;
            $add = function (string $class, $current, $expected, string $details) use (&$items, $port, $device) {
                $items[] = [
                    'id' => $port->id.':'.$class,
                    'class' => $class,
                    'severity' => self::CLASSES[$class],
                    'acceptable' => in_array($class, self::ACCEPTABLE, true),
                    'current' => $current === null ? null : (string) $current,
                    'expected' => $expected === null ? null : (string) $expected,
                    'details' => $details,
                    'port' => ['id' => $port->id, 'name' => $port->name],
                    'device' => ['id' => $device->id, 'name' => $device->name, 'type' => $device->type, 'location' => $this->graph->locationPath($device->location_id)],
                    'observed_at' => $port->observed_at?->toIso8601String(),
                ];
            };

            $expectedVlans = $port->vlans->where('is_expected', true);
            $actualVlans = $port->vlans->where('is_expected', false);
            $hasExpected = $port->expected_speed !== null || filled($port->expected_ip) || filled($port->expected_hostname)
                || $port->expected_dhcp !== null || $expectedVlans->isNotEmpty();
            $branches = $trace->fromPort($port->id)['branches'];
            $connected = $branches !== [];

            if ($observed) {
                if ($port->expected_speed !== null && $port->speed !== $port->expected_speed) {
                    $add('speed-mismatch', $port->speed, $port->expected_speed, __('Geschwindigkeit weicht vom Soll ab'));
                }
                if (filled($port->observed_name) && mb_strtolower(trim($port->observed_name)) !== mb_strtolower(trim($port->name))) {
                    $add('name-mismatch', $port->observed_name, $port->name, __('Portname im Gerät weicht von der Doku ab'));
                }
                if ($expectedVlans->isNotEmpty()) {
                    $pvid = fn ($set) => $set->firstWhere('tagged', false)?->vlan;
                    $tagged = fn ($set) => $set->where('tagged', true)->pluck('vlan')->sort()->implode(',');
                    if ($pvid($actualVlans) !== $pvid($expectedVlans)) {
                        $add('pvid-mismatch', $pvid($actualVlans), $pvid($expectedVlans), __('Untagged VLAN weicht vom Soll ab'));
                    }
                    if ($tagged($actualVlans) !== $tagged($expectedVlans)) {
                        $add('tagged-vlan-mismatch', $tagged($actualVlans), $tagged($expectedVlans), __('Tagged VLANs weichen vom Soll ab'));
                    }
                }
                if (filled($port->expected_ip) && mb_strtolower((string) $port->ip) !== mb_strtolower($port->expected_ip)) {
                    $add(blank($port->ip) ? 'ip-missing' : 'ip-mismatch', $port->ip, $port->expected_ip, __('IP-Adresse weicht vom Soll ab'));
                }
                if (filled($port->expected_hostname) && mb_strtolower((string) $port->hostname) !== mb_strtolower($port->expected_hostname)) {
                    $add('hostname-mismatch', $port->hostname, $port->expected_hostname, __('Hostname weicht vom Soll ab'));
                }
                if ($port->expected_dhcp !== null && $port->dhcp !== null && $port->dhcp !== $port->expected_dhcp) {
                    $add('dhcp-mismatch', $port->dhcp ? 'dhcp' : 'statisch', $port->expected_dhcp ? 'dhcp' : 'statisch', __('Adressvergabe weicht vom Soll ab'));
                }
                if ($port->oper_status === 'down' && ($hasExpected || $connected)) {
                    $add('oper-down', 'down', 'up', __('Port ist ohne Link, obwohl er dokumentiert ist'));
                }
            }

            if ($device->last_observed_at && ($hasExpected || $connected)
                && (! $observed || $port->observed_at->lt($device->last_observed_at->copy()->subMinutes(5)))) {
                $add('orphaned-port', null, 'im letzten Abgleich', __('Port fehlt im letzten Abgleich des Geräts'));
            }
            if (! $device->last_observed_at && ! $observed && $hasExpected && $device->isInfrastructure()) {
                $add('missing-scan-state', null, 'beobachtet', __('Soll gepflegt, aber das Gerät wurde noch nie abgeglichen'));
            }

            // LLDP-Nachbar gegen dokumentierten Endpunkt
            $neighbor = $port->neighbors->first();
            $endpoint = null;
            foreach ($branches as $branch) {
                $endpoint ??= CableTrace::endpoint($branch);
            }
            $neighborLabel = $neighbor ? trim(($neighbor->remote_sys_name ?? $neighbor->remote_chassis_id).' / '.($neighbor->remote_port_id ?? $neighbor->remote_port_desc), ' /') : null;
            $endpointLabel = $endpoint ? $endpoint['device']['name'].' / '.$endpoint['name'] : null;
            if ($neighbor && $endpoint) {
                $sysDiffers = filled($neighbor->remote_sys_name) && mb_strtolower($neighbor->remote_sys_name) !== mb_strtolower($endpoint['device']['name']);
                $portDiffers = filled($neighbor->remote_port_id) && ! PortNames::same($neighbor->remote_port_id, $endpoint['name'])
                    && ! (filled($neighbor->remote_port_desc) && PortNames::same($neighbor->remote_port_desc, $endpoint['name']));
                if ($sysDiffers || $portDiffers) {
                    $add('neighbor-mismatch', $neighborLabel, $endpointLabel, __('LLDP-Nachbar passt nicht zur dokumentierten Verbindung'));
                }
            } elseif ($neighbor && ! $connected && isset($knownNames[mb_strtolower((string) $neighbor->remote_sys_name)])) {
                $add('unexpected-neighbor', $neighborLabel, null, __('Bekanntes Gerät per LLDP gesehen, aber keine Verbindung dokumentiert'));
            } elseif (! $neighbor && $endpoint && $observed && $port->oper_status !== 'down'
                && in_array($endpoint['device']['type'], config('network.infrastructure_types'), true)) {
                $add('neighbor-missing', null, $endpointLabel, __('Dokumentierte Verbindung zu Infrastruktur, aber kein LLDP-Nachbar'));
            }
        }

        return $items;
    }

    /** „Soll übernehmen“: Ist-Wert wird Soll (bewusste Aktion, Journal + Audit) */
    public static function accept(DevicePort $port, string $class): void
    {
        match ($class) {
            'speed-mismatch' => $port->update(['expected_speed' => $port->speed]),
            'name-mismatch' => $port->update(['name' => $port->observed_name]),
            'ip-missing', 'ip-mismatch' => $port->update(['expected_ip' => $port->ip]),
            'hostname-mismatch' => $port->update(['expected_hostname' => $port->hostname]),
            'dhcp-mismatch' => $port->update(['expected_dhcp' => $port->dhcp]),
            'pvid-mismatch', 'tagged-vlan-mismatch' => self::copyVlans($port),
            default => throw new \InvalidArgumentException(__('Drift-Klasse :class kann nicht übernommen werden.', ['class' => $class])),
        };
    }

    private static function copyVlans(DevicePort $port): void
    {
        $port->vlans()->where('is_expected', true)->delete();
        foreach ($port->vlans()->where('is_expected', false)->get() as $v) {
            $port->vlans()->create(['vlan' => $v->vlan, 'tagged' => $v->tagged, 'is_expected' => true]);
        }
    }
}
