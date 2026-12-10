<?php

namespace App\Support;

/**
 * Beschriftungen aus Konstanten und Konfiguration übersetzen (#11). Konstanten und Konfigurationsdateien
 * dürfen kein __() enthalten; übersetzt wird deshalb erst bei der Ausgabe.
 */
final class Labels
{
    /** Schlüssel, deren Werte in verschachtelten Einträgen Text sind */
    private const TEXT_KEYS = ['label', 'hint', 'description', 'title'];

    /** Liste key => Beschriftung; verschachtelte Einträge nur in den Text-Schlüsseln */
    public static function tr(array $labels): array
    {
        return array_map(fn ($value) => match (true) {
            is_string($value) => __($value),
            is_array($value) => self::texts($value),
            default => $value,
        }, $labels);
    }

    private static function texts(array $item): array
    {
        foreach ($item as $key => $value) {
            if (is_string($value) && in_array($key, self::TEXT_KEYS, true)) {
                $item[$key] = __($value);
            } elseif (is_array($value)) {
                $item[$key] = self::texts($value);
            }
        }

        return $item;
    }
}
