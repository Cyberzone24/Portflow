<?php

namespace Modules\Network\Services\Exchange;

use InvalidArgumentException;

/** CSV lesen und schreiben (Semikolon und UTF-8 mit BOM, damit Excel die Datei direkt öffnet) */
final class Csv
{
    public static function write(array $columns, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\u{FEFF}");
        fputcsv($out, $columns, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn ($c) => self::cell($row[$c] ?? null), $columns), ';', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * Liest eine CSV-Datei mit Kopfzeile. Trennzeichen (; , Tab) wird an der Kopfzeile erkannt.
     *
     * @return array<int, array<string, ?string>> Zeilennummer der Datei → Spalte → Wert (leer = null)
     */
    public static function read(string $content): array
    {
        $content = preg_replace('/^\x{FEFF}/u', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            // Ältere Excel-Exporte
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\n|\r/', $content, 2);
        $first = $lines[0] ?? '';
        $delimiter = collect([';', ',', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $in = fopen('php://temp', 'r+');
        fwrite($in, $content);
        rewind($in);
        $header = fgetcsv($in, null, $delimiter, '"', '');
        if (! $header || count(array_filter($header, fn ($h) => trim((string) $h) !== '')) === 0) {
            throw new InvalidArgumentException(__('Die Datei hat keine Kopfzeile.'));
        }
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $header);

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($in, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($values === [null] || count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $row = [];
            foreach ($header as $i => $name) {
                if ($name === '') {
                    continue;
                }
                $value = isset($values[$i]) ? trim((string) $values[$i]) : '';
                $row[$name] = $value === '' ? null : $value;
            }
            $rows[$line] = $row;
        }
        fclose($in);

        return $rows;
    }

    private static function cell(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'ja' : 'nein',
            default => (string) $value,
        };
    }
}
