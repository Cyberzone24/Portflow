<?php

namespace Modules\Network\Support;

/**
 * Namensregeln für Ports und Dosen (aus DEV api/cli_record_link.php, unverändert in der Semantik).
 */
final class PortNames
{
    /** Vergleichsschlüssel: Kleinschreibung, ohne Leerzeichen, führende Nullen in Zahlen entfernt („G.05“ = „g.5“) */
    public static function matchKey(string $name): string
    {
        $normalized = mb_strtolower(preg_replace('/\s+/u', '', trim($name)) ?? '');
        if ($normalized === '') {
            return '';
        }

        return preg_replace_callback('/\d+/', fn ($m) => ltrim($m[0], '0') === '' ? '0' : ltrim($m[0], '0'), $normalized) ?? $normalized;
    }

    public static function same(string $a, string $b): bool
    {
        $ka = self::matchKey($a);

        return $ka !== '' && $ka === self::matchKey($b);
    }

    /** „1.4/G.15-16“ → [„1.4/G.15“, „1.4/G.16“]; ohne Bereich → [Eingabe] */
    public static function expandRange(string $caption): array
    {
        $text = preg_replace('/\s+/u', '', trim($caption)) ?? '';
        if ($text === '') {
            return [];
        }
        if (! preg_match('/^(?P<prefix>.*?)(?P<start>\d+)-(?P<end>\d+)$/', $text, $m)) {
            return [$text];
        }
        $start = (int) $m['start'];
        $end = (int) $m['end'];
        if (abs($end - $start) > 47) {
            return [$text]; // kein Bereich, sondern ein Name mit Bindestrich
        }
        $width = max(strlen($m['start']), strlen($m['end']));
        $ports = [];
        $step = $end >= $start ? 1 : -1;
        for ($n = $start; ; $n += $step) {
            $ports[] = $m['prefix'].str_pad((string) $n, $width, '0', STR_PAD_LEFT);
            if ($n === $end) {
                break;
            }
        }

        return $ports;
    }

    /** Doppeldose aus einem Port ableiten: „G.15“ → Gerät „G.15-16“ mit Ports G.15/G.16 (ungerade/gerade) */
    public static function pairedOutlet(string $caption): ?array
    {
        $text = preg_replace('/\s+/u', '', trim($caption)) ?? '';
        if ($text === '' || ! preg_match('/^(?P<prefix>.*?)(?P<number>\d+)$/', $text, $m)) {
            return null;
        }
        $number = (int) $m['number'];
        $first = $number % 2 === 1 ? $number : $number - 1;
        if ($first <= 0) {
            return null;
        }
        $width = strlen($m['number']);
        $a = str_pad((string) $first, $width, '0', STR_PAD_LEFT);
        $b = str_pad((string) ($first + 1), $width, '0', STR_PAD_LEFT);

        return ['caption' => $m['prefix'].$a.'-'.$b, 'ports' => [$m['prefix'].$a, $m['prefix'].$b]];
    }

    /** Eindeutige Namen (nach Vergleichsschlüssel), Reihenfolge bleibt */
    public static function unique(array $values): array
    {
        $result = [];
        $seen = [];
        foreach ($values as $value) {
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }
            $key = self::matchKey($text) ?: mb_strtolower($text);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $text;
            }
        }

        return $result;
    }

    /**
     * Dose normalisieren (DEV cli_normalize_outlet): Ein einzelner Port wird zur Doppeldose,
     * ein Bereich wird aufgelöst, der erfasste Port steht immer in der Portliste.
     *
     * @return array{outlet_caption: string, recorded_port: string, ports: list<string>}
     */
    public static function normalizeOutlet(string $outletCaption, string $recordedPort, array $outletPorts = []): array
    {
        $caption = preg_replace('/\s+/u', '', trim($outletCaption)) ?? '';
        $recorded = preg_replace('/\s+/u', '', trim($recordedPort)) ?? '';
        $ports = self::unique($outletPorts);

        if ($caption !== '' && ! $ports) {
            $ports = self::expandRange($caption);
        }
        if ($recorded === '' && $ports) {
            $recorded = $ports[0];
        }
        if ($recorded === '' && $caption !== '') {
            $recorded = $caption;
        }
        if (! $ports && $recorded !== '') {
            $ports[] = $recorded;
        }
        if (count($ports) === 1 && ($paired = self::pairedOutlet($recorded !== '' ? $recorded : $ports[0]))) {
            $caption = $paired['caption'];
            $ports = $paired['ports'];
        }
        if ($caption === '') {
            $paired = self::pairedOutlet($recorded !== '' ? $recorded : ($ports[0] ?? ''));
            $caption = $paired['caption'] ?? ($ports[0] ?? '');
        }
        if ($recorded !== '' && ! in_array($recorded, $ports, true)) {
            array_unshift($ports, $recorded);
            $ports = self::unique($ports);
        }

        return ['outlet_caption' => $caption, 'recorded_port' => $recorded, 'ports' => array_values($ports)];
    }

    /**
     * Portnamen aus Gruppen erzeugen, z. B. [{count: 24, prefix: "GE0/0/", start: 1}, {count: 4, prefix: "XGE0/0/", type: "sfp"}].
     *
     * @return list<array{name: string, type: string}>
     */
    public static function generate(array $groups): array
    {
        $ports = [];
        foreach ($groups as $group) {
            $count = (int) ($group['count'] ?? 0);
            $start = (int) ($group['start'] ?? 1);
            $pad = (int) ($group['pad'] ?? 0);
            for ($i = 0; $i < $count; $i++) {
                $ports[] = [
                    'name' => ($group['prefix'] ?? '').str_pad((string) ($start + $i), $pad, '0', STR_PAD_LEFT).($group['suffix'] ?? ''),
                    'type' => $group['type'] ?? 'rj45',
                ];
            }
        }

        return $ports;
    }
}
