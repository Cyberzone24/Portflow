<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\CheckContext;

/** Freigeschaltete Switch-Ports ohne Link und ohne dokumentierte Verbindung: jeder kann sich dort einstecken */
class UnusedPortActive extends BaseRule
{
    public function key(): string
    {
        return 'port.unused_active';
    }

    public function severity(): string
    {
        return 'low';
    }

    public function name(): string
    {
        return __('Ungenutzte Ports aktiv');
    }

    public function description(): string
    {
        return __('Switch-Ports sind eingeschaltet, haben keinen Link und keine dokumentierte Verbindung. Abschalten oder einem isolierten VLAN zuweisen.');
    }

    public function defaults(): array
    {
        // Nur Ports in diesen VLANs melden (leer = alle), z. B. [1] für das Standard-VLAN
        return ['vlans' => []];
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $connected = $context->connectedPortIds();
        $vlans = array_map('intval', (array) ($options['vlans'] ?? []));
        $devices = $context->infrastructure()->where('type', 'switch')->keyBy('id');

        foreach ($context->infrastructurePorts()->groupBy('device_id') as $deviceId => $ports) {
            $device = $devices->get($deviceId);
            if (! $device) {
                continue;
            }
            $hits = $ports->filter(function ($p) use ($connected, $vlans) {
                if ($p->observed_at === null || $p->admin_status !== 'up' || $p->oper_status !== 'down' || isset($connected[$p->id])) {
                    return false;
                }
                $native = $p->vlans->where('is_expected', false)->firstWhere('tagged', false)?->vlan;

                return ! $vlans || in_array($native, $vlans, true);
            });
            if ($hits->isEmpty()) {
                continue;
            }
            $names = $hits->pluck('name')->all();
            yield [
                'fingerprint' => $device->id,
                'title' => __(':name: :count ungenutzte Ports aktiv', ['name' => $device->name, 'count' => count($names)]),
                'details' => __('Ohne Link und ohne dokumentierte Verbindung: :ports', ['ports' => self::list($names, 20)]),
                'subject' => $device,
                'site_id' => $device->site_id,
                'data' => ['ports' => $hits->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->all()],
            ];
        }
    }
}
