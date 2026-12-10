<?php

namespace Modules\Security\Checks\Rules;

use App\Support\Ip;
use App\Support\Mac;
use Modules\Security\Checks\CheckContext;

/** Management-Adressen der Infrastruktur liegen im selben Netz wie Clients */
class ManagementInClientNetwork extends BaseRule
{
    public function key(): string
    {
        return 'network.mgmt_shared';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function name(): string
    {
        return __('Management im Client-Netz');
    }

    public function description(): string
    {
        return __('Switches, Access Points oder Gateways sind im selben Netz erreichbar wie Arbeitsplätze. Empfehlung: eigenes Management-VLAN mit Zugriff nur für Admins.');
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $infra = $context->infrastructure()->filter(fn ($d) => $d->mgmt_ip);
        $infraMacs = $context->infrastructure()->pluck('mac_address')->map(fn ($m) => Mac::normalize($m))->filter()->flip()->all();
        $clients = $context->nodes()->filter(fn ($n) => $n->ip && ! isset($infraMacs[Mac::normalize($n->mac_address)]))->unique('mac_address');

        foreach ($context->ipRanges() as $range) {
            $managed = $infra->filter(fn ($d) => Ip::inCidr($d->mgmt_ip, $range->cidr));
            if ($managed->isEmpty()) {
                continue;
            }
            $inRange = $clients->filter(fn ($n) => Ip::inCidr($n->ip, $range->cidr));
            if ($inRange->isEmpty()) {
                continue;
            }
            $net = trim(($range->vlan ? "VLAN {$range->vlan->vid} " : '').($range->name ? __('„:name“ ', ['name' => $range->name]) : '')."({$range->cidr})");
            yield [
                'fingerprint' => $range->id,
                'title' => __('Management im Client-Netz :net', ['net' => $net]),
                'details' => __(':count Infrastrukturgeräte (:names) teilen sich das Netz mit :clients Clients.', ['count' => $managed->count(), 'names' => self::list($managed->pluck('name')->all(), 8), 'clients' => $inRange->count()]),
                'subject' => $range,
                'subject_label' => $net,
                'site_id' => $range->site_id,
                'data' => ['devices' => $managed->pluck('id')->values()->all(), 'clients' => $inRange->count()],
            ];
        }
    }
}
