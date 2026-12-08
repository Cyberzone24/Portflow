<?php

namespace App\Support;

/** IPv4/IPv6-Hilfen: Adresse in Netz, Netz in Netz */
final class Ip
{
    /** Liegt die Adresse im Netz (z. B. „10.0.10.0/24“)? Unterschiedliche Adressfamilien → false. */
    public static function inCidr(?string $ip, ?string $cidr): bool
    {
        if (! $ip || ! $cidr || ! str_contains($cidr, '/')) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr, 2);
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b) || ! ctype_digit($bits)) {
            return false;
        }
        $bits = (int) $bits;
        if ($bits > strlen($a) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($a, $b, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    /** Liegt das Netz $inner vollständig in $outer? */
    public static function cidrWithin(string $inner, string $outer): bool
    {
        [$net, $bits] = array_pad(explode('/', $inner, 2), 2, null);
        [, $outerBits] = array_pad(explode('/', $outer, 2), 2, null);
        if ($bits === null || $outerBits === null) {
            return false;
        }

        return (int) $bits >= (int) $outerBits && self::inCidr($net, $outer);
    }

    /** Anzahl Adressen eines IPv4-Netzes (IPv6: null) */
    public static function size(string $cidr): ?int
    {
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        if (! filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $bits === null) {
            return null;
        }

        return 2 ** (32 - (int) $bits);
    }
}
