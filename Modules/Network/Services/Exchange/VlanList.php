<?php

namespace Modules\Network\Services\Exchange;

use InvalidArgumentException;

/** VLAN-Liste eines Ports als Text: „10u 20t 30t“ (u = untagged, t = tagged; ohne Buchstabe = tagged) */
final class VlanList
{
    public static function format(iterable $vlans): ?string
    {
        $parts = [];
        foreach ($vlans as $v) {
            $parts[] = $v->vlan.($v->tagged ? 't' : 'u');
        }

        return $parts ? implode(' ', $parts) : null;
    }

    /** @return list<array{vlan: int, tagged: bool}> */
    public static function parse(?string $text): array
    {
        $result = [];
        foreach (preg_split('/[\s,;]+/', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (! preg_match('/^(\d{1,4})([ut]?)$/i', $token, $m) || (int) $m[1] < 1 || (int) $m[1] > 4094) {
                throw new InvalidArgumentException(__('Ungültiges VLAN „:token“ (Beispiel: 10u 20t).', ['token' => $token]));
            }
            $vid = (int) $m[1];
            if (isset($result[$vid])) {
                throw new InvalidArgumentException("VLAN {$vid} doppelt.");
            }
            $result[$vid] = ['vlan' => $vid, 'tagged' => strtolower($m[2]) !== 'u'];
        }
        if (count(array_filter($result, fn ($v) => ! $v['tagged'])) > 1) {
            throw new InvalidArgumentException(__('Nur ein untagged VLAN je Port.'));
        }

        return array_values($result);
    }
}
