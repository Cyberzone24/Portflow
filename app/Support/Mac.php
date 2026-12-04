<?php

namespace App\Support;

/** MAC-Adressen einheitlich als AA:BB:CC:DD:EE:FF (wie Cybertools), egal in welcher Schreibweise geliefert */
final class Mac
{
    public static function normalize(?string $value): ?string
    {
        $hex = strtoupper(preg_replace('/[^0-9a-fA-F]/', '', (string) $value));

        return strlen($hex) === 12 ? implode(':', str_split($hex, 2)) : null;
    }
}
