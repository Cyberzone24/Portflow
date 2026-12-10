<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\CheckContext;

class WlanWeakEncryption extends BaseRule
{
    public function key(): string
    {
        return 'wlan.weak_crypto';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function name(): string
    {
        return __('Schwache WLAN-Verschlüsselung');
    }

    public function description(): string
    {
        return __('WEP, WPA (v1) oder TKIP sind gebrochen bzw. veraltet. Mindestens WPA2 mit AES (CCMP), besser WPA3.');
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        foreach ($context->wlans()->where('enabled', true) as $wlan) {
            $weak = array_values(array_filter([
                $wlan->security === 'wep' ? 'WEP' : null,
                $wlan->protocol === 'wpa1' ? __('WPA (v1) zugelassen') : null,
                in_array($wlan->encryption, ['tkip', 'auto'], true) ? ($wlan->encryption === 'tkip' ? 'TKIP' : __('TKIP zugelassen (auto)')) : null,
            ]));
            if (! $weak) {
                continue;
            }
            yield [
                'fingerprint' => $wlan->id,
                'severity' => $wlan->security === 'wep' ? 'critical' : 'high',
                'title' => __('WLAN „:ssid“: :problems', ['ssid' => $wlan->ssid, 'problems' => implode(', ', $weak)]),
                'details' => __('Aktuell: :security_label. Auf WPA2/WPA3 mit CCMP umstellen.', ['security_label' => $wlan->securityLabel()]),
                'subject' => $wlan,
                'subject_label' => $wlan->ssid,
                'site_id' => $wlan->site_id,
            ];
        }
    }
}
