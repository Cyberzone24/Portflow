<?php

namespace Modules\Sensors\Services;

use App\Support\Ip;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\IpRange;
use Modules\Sensors\Models\ScanPolicy;

/**
 * Begrenzung aktiver Scans: Ziele nur innerhalb dokumentierter IP-Bereiche des Kunden (bzw. des Standorts
 * des Sensors), ohne Ausschlüsse der Scan-Richtlinie, mit Größenlimit. Nur IPv4.
 */
class ScanScope
{
    /**
     * @param  list<string>  $targets  CIDR oder einzelne IPv4-Adressen
     * @return list<string> normalisierte Ziele (CIDR)
     *
     * @throws ScanException
     */
    public function validateTargets(Customer $customer, ?string $siteId, array $targets, ?int $maxAddresses = null): array
    {
        $ranges = IpRange::query()->where('customer_id', $customer->id)
            ->when($siteId, fn ($q) => $q->where(fn ($q) => $q->where('site_id', $siteId)->orWhereNull('site_id')))
            ->pluck('cidr');

        $normalized = [];
        $total = 0;
        foreach ($targets as $target) {
            $cidr = self::normalize((string) $target);
            if (! $cidr) {
                throw new ScanException(__('Ungültiges Ziel „:target“ (IPv4-Adresse oder -Netz, z. B. 10.0.10.0/24).', ['target' => $target]));
            }
            if (! $ranges->contains(fn ($r) => Ip::cidrWithin($cidr, $r))) {
                throw new ScanException(($siteId ? __('Ziel :cidr liegt in keinem dokumentierten IP-Bereich dieses Standorts.', ['cidr' => $cidr]) : __('Ziel :cidr liegt in keinem dokumentierten IP-Bereich des Kunden.', ['cidr' => $cidr])));
            }
            $total += Ip::size($cidr);
            $normalized[] = $cidr;
        }
        if (! $normalized) {
            throw new ScanException(__('Keine Ziele angegeben.'));
        }
        $max = $maxAddresses ?? (int) config('sensors.discovery.max_addresses', 4096);
        if ($total > $max) {
            throw new ScanException(__('Zu viele Adressen (:total); höchstens :max je Auftrag.', ['total' => $total, 'max' => $max]));
        }

        return array_values(array_unique($normalized));
    }

    /** Richtlinie für Kunde und Standort: Standort-Eintrag vor Kunden-Eintrag, Ausschlüsse beider */
    public function policy(string $customerId, ?string $siteId): array
    {
        $policies = ScanPolicy::query()->where('customer_id', $customerId)
            ->where(fn ($q) => $q->whereNull('site_id')->when($siteId, fn ($q) => $q->orWhere('site_id', $siteId)))
            ->get()->sortBy(fn ($p) => $p->site_id ? 0 : 1)->values();

        $pick = fn (string $field) => $policies->first(fn ($p) => $p->{$field} !== null)?->{$field};
        $window = $policies->first(fn ($p) => $p->window_start && $p->window_end);

        return [
            'exclusions' => $policies->flatMap(fn ($p) => $p->exclusions ?? [])->unique()->values()->all(),
            'max_rate' => $pick('max_rate') ?? (int) config('sensors.discovery.max_rate'),
            'top_ports' => $pick('top_ports') ?? (int) config('sensors.discovery.top_ports'),
            'window' => $window,
        ];
    }

    public static function normalize(string $target): ?string
    {
        $target = trim($target);
        if (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $target.'/32';
        }
        if (! preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $target, $m) || ! filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (int) $m[2] > 32) {
            return null;
        }
        // Netzadresse bilden (10.0.10.7/24 → 10.0.10.0/24)
        $bits = (int) $m[2];
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;

        return long2ip(ip2long($m[1]) & $mask).'/'.$bits;
    }

    /** Liegt eine Adresse in einem der Netze? */
    public static function covered(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            $c = self::normalize((string) $cidr);
            if ($c && Ip::inCidr($ip, $c)) {
                return true;
            }
        }

        return false;
    }
}
