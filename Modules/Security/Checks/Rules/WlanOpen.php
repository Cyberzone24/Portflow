<?php

namespace Modules\Security\Checks\Rules;

use Modules\Network\Models\Wlan;
use Modules\Security\Checks\CheckContext;

class WlanOpen extends BaseRule
{
    public function key(): string
    {
        return 'wlan.open';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function name(): string
    {
        return 'Offenes WLAN';
    }

    public function description(): string
    {
        return 'WLAN ohne Verschlüsselung. Bei Gast-WLANs mit Captive Portal niedrig bewertet, sonst hoch.';
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        foreach ($context->wlans()->where('enabled', true)->where('security', 'open') as $wlan) {
            /** @var Wlan $wlan */
            yield [
                'fingerprint' => $wlan->id,
                'severity' => $wlan->is_guest ? 'low' : 'high',
                'title' => "WLAN „{$wlan->ssid}“ ist unverschlüsselt",
                'details' => $wlan->is_guest
                    ? 'Gast-WLAN ohne Verschlüsselung: Datenverkehr der Gäste ist mitlesbar. Besser WPA2/WPA3 mit Gast-Passwort oder OWE.'
                    : 'Firmen-WLAN ohne Verschlüsselung: jeder in Funkreichweite ist im Netz.',
                'subject' => $wlan,
                'subject_label' => $wlan->ssid,
                'site_id' => $wlan->site_id,
            ];
        }
    }
}
