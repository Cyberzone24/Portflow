<?php

namespace Modules\Security\Checks\Rules;

use App\Support\Mac;
use Modules\Security\Checks\CheckContext;

/** Am Switch gesehene MAC ist weder in Portflow noch im Cybertools-Inventar des Kunden bekannt */
class UnknownClient extends BaseRule
{
    public function key(): string
    {
        return 'client.unknown';
    }

    public function severity(): string
    {
        return 'low';
    }

    public function name(): string
    {
        return __('Unbekanntes Gerät im Netz');
    }

    public function description(): string
    {
        return __('Eine im Netz gesehene MAC-Adresse gehört zu keinem dokumentierten Gerät (Portflow oder Cybertools-Inventar). Gast-VLANs sind ausgenommen.');
    }

    public function defaults(): array
    {
        return ['max_age_hours' => 48, 'exclude_vlans' => []];
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $known = $context->knownMacs();
        $since = now()->subHours(max(1, (int) ($options['max_age_hours'] ?? 48)));
        $excluded = array_merge($context->guestVids(), array_map('intval', (array) ($options['exclude_vlans'] ?? [])));

        foreach ($context->nodes()->sortByDesc('last_seen_at')->unique('mac_address') as $node) {
            $mac = Mac::normalize($node->mac_address);
            if (! $mac || isset($known[$mac]) || $node->last_seen_at < $since || ($node->vlan && in_array($node->vlan, $excluded, true))) {
                continue;
            }
            $label = $node->hostname ?: $mac;
            yield [
                'fingerprint' => $mac,
                'title' => __('Unbekanntes Gerät :label', ['label' => $label]),
                'details' => __('Gesehen an :device · :port', ['device' => $node->device_name, 'port' => $node->port_name]).($node->ip ? ", IP {$node->ip}" : '').($node->vlan ? ", VLAN {$node->vlan}" : '').'.',
                'subject_type' => 'DevicePort',
                'subject_id' => $node->device_port_id,
                'subject_label' => "{$node->device_name} · {$node->port_name}",
                'site_id' => $node->site_id,
                'host' => $node->ip,
                'data' => ['mac' => $mac, 'hostname' => $node->hostname, 'vlan' => $node->vlan, 'device_id' => $node->device_id],
            ];
        }
    }
}
