<?php

namespace Modules\Security\Services;

/**
 * CPE-Hilfen für den CVE-Abgleich: nmap liefert CPE 2.2 („cpe:/a:openbsd:openssh:7.4p1“), die NVD erwartet 2.3.
 * Herstellernamen weichen teils ab (nmap „igor_sysoev:nginx“, NVD „f5:nginx“): Zuordnung über security.cve.aliases.
 */
final class Cpe
{
    /** Vorabversionen sind kleiner als die Version ohne Zusatz (1.0rc1 < 1.0), andere Zusätze größer (7.4p1 > 7.4) */
    private const PRERELEASE = ['alpha', 'a', 'beta', 'b', 'rc', 'pre', 'preview', 'dev', 'snapshot'];

    /**
     * @return array{part: string, vendor: string, product: string, version: string, query: string}|null
     *                                                                                                   null ohne Version oder bei unbrauchbarer Angabe
     */
    public static function fromNmap(string $uri, ?array $aliases = null): ?array
    {
        if (! preg_match('#^cpe:/([aho]):([^:]+):([^:]+):([^:]+)#i', trim($uri), $m)) {
            return null;
        }
        [$part, $vendor, $product, $version] = array_map(fn ($v) => mb_strtolower(rawurldecode($v)), array_slice($m, 1));
        if ($version === '' || $version === '*' || $version === '-') {
            return null;
        }
        $aliases ??= (array) config('security.cve.aliases', []);
        if (isset($aliases["{$vendor}:{$product}"])) {
            [$vendor, $product] = explode(':', $aliases["{$vendor}:{$product}"], 2);
        }

        return [
            'part' => $part, 'vendor' => $vendor, 'product' => $product, 'version' => $version,
            'query' => 'cpe:2.3:'.implode(':', [$part, self::escape($vendor), self::escape($product), self::escape($version)]).':*:*:*:*:*:*:*',
        ];
    }

    /** CPE-2.3-Kriterium zerlegen: Teile mit Backslash-Maskierung, Werte ohne Maskierung */
    public static function split(string $criteria): ?array
    {
        $parts = preg_split('/(?<!\\\\):/', $criteria);
        if (count($parts) < 7 || $parts[0] !== 'cpe' || $parts[1] !== '2.3') {
            return null;
        }
        $clean = fn ($v) => mb_strtolower(stripslashes($v));

        return ['part' => $parts[2], 'vendor' => $clean($parts[3]), 'product' => $clean($parts[4]), 'version' => $clean($parts[5]), 'update' => $clean($parts[6])];
    }

    /**
     * Trifft ein NVD-cpeMatch-Eintrag auf die erkannte Version zu? Exakte Version (mit Toleranz für den
     * Update-Zusatz, z. B. 7.4 + p1) oder Versionsbereich. „Alle Versionen“ ohne Bereich zählt nicht (zu unscharf).
     */
    public static function matches(array $match, array $cpe): bool
    {
        if (! ($match['vulnerable'] ?? false) || ! ($c = self::split((string) ($match['criteria'] ?? '')))) {
            return false;
        }
        if ($c['vendor'] !== $cpe['vendor'] || $c['product'] !== $cpe['product']) {
            return false;
        }
        $v = $cpe['version'];
        $range = array_intersect_key($match, array_flip(['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding']));
        if ($range) {
            return (! isset($range['versionStartIncluding']) || self::compare($v, $range['versionStartIncluding']) >= 0)
                && (! isset($range['versionStartExcluding']) || self::compare($v, $range['versionStartExcluding']) > 0)
                && (! isset($range['versionEndIncluding']) || self::compare($v, $range['versionEndIncluding']) <= 0)
                && (! isset($range['versionEndExcluding']) || self::compare($v, $range['versionEndExcluding']) < 0);
        }
        if (in_array($c['version'], ['*', '-', ''], true)) {
            return false;
        }
        if (self::compare($c['version'], $v) === 0) {
            return true;
        }
        $update = in_array($c['update'], ['*', '-', ''], true) ? '' : $c['update'];

        return $update !== '' ? self::compare($c['version'].$update, $v) === 0 : self::compare($c['version'], self::base($v)) === 0;
    }

    /** Versionsvergleich wie bei Paketen: Zahlen numerisch, Buchstaben lexikalisch, Vorabversionen kleiner */
    public static function compare(string $a, string $b): int
    {
        $ta = self::tokens($a);
        $tb = self::tokens($b);
        for ($i = 0, $n = max(count($ta), count($tb)); $i < $n; $i++) {
            $x = $ta[$i] ?? null;
            $y = $tb[$i] ?? null;
            if ($x === null || $y === null) {
                $rest = $x ?? $y;
                if ($rest === 0) {
                    continue; // 1.18 = 1.18.0
                }
                $sign = $x === null ? -1 : 1; // die längere Version ist größer …
                if (! is_int($rest) && in_array($rest, self::PRERELEASE, true)) {
                    $sign = -$sign;           // … außer der Rest ist eine Vorabversion
                }

                return $sign;
            }
            if (is_int($x) && is_int($y)) {
                if ($x !== $y) {
                    return $x <=> $y;
                }
            } elseif (is_int($x) !== is_int($y)) {
                return is_int($x) ? 1 : -1;
            } elseif ($x !== $y) {
                return strcmp($x, $y) <=> 0;
            }
        }

        return 0;
    }

    /** Version ohne Buchstaben-Zusatz am Ende: 7.4p1 → 7.4 */
    private static function base(string $version): string
    {
        return preg_replace('/[a-z]+\d*$/i', '', $version) ?: $version;
    }

    /** @return list<int|string> */
    private static function tokens(string $version): array
    {
        preg_match_all('/\d+|[a-z]+/i', mb_strtolower($version), $m);

        return array_map(fn ($t) => ctype_digit($t) ? (int) $t : $t, $m[0]);
    }

    private static function escape(string $value): string
    {
        return preg_replace('/([^a-z0-9._\-])/i', '\\\\$1', $value);
    }
}
