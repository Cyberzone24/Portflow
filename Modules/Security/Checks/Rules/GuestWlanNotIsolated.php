<?php

namespace Modules\Security\Checks\Rules;

use Modules\Network\Models\Wlan;
use Modules\Security\Checks\CheckContext;

/** Gast-WLAN ohne Client-Isolation bzw. im selben VLAN wie das Firmennetz */
class GuestWlanNotIsolated extends BaseRule
{
    public function key(): string
    {
        return 'wlan.guest_isolation';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function name(): string
    {
        return 'Gast-WLAN nicht getrennt';
    }

    public function description(): string
    {
        return 'Gäste sehen sich gegenseitig (keine Client-Isolation) oder landen im selben VLAN wie Firmengeräte.';
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $wlans = $context->wlans()->where('enabled', true);
        $corporateVids = $wlans->where('is_guest', false)->map(fn (Wlan $w) => $w->vlan?->vid ?? 1)->unique()->all();

        foreach ($wlans->where('is_guest', true) as $wlan) {
            $problems = [];
            if ($wlan->client_isolation === false) {
                $problems[] = 'keine Client-Isolation';
            }
            $vid = $wlan->vlan?->vid ?? 1;
            if (in_array($vid, $corporateVids, true)) {
                $problems[] = "gleiches VLAN ({$vid}) wie ein Firmen-WLAN";
            } elseif (! $wlan->vlan_id) {
                $problems[] = 'kein eigenes VLAN';
            }
            if (! $problems) {
                continue;
            }
            yield [
                'fingerprint' => $wlan->id,
                'title' => "Gast-WLAN „{$wlan->ssid}“: ".implode(', ', $problems),
                'subject' => $wlan,
                'subject_label' => $wlan->ssid,
                'site_id' => $wlan->site_id,
                'data' => ['problems' => $problems],
            ];
        }
    }
}
