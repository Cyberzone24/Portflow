<?php

namespace Modules\Unifi\Services;

use App\Support\Mac;

/**
 * Übersetzt Antworten der UniFi-APIs in ein neutrales Abbild („Snapshot“), das UnifiSync schreibt.
 * Alle Feldnamen der Konsole stehen nur hier. Sie sind aus Dokumentation und Controller-Antworten
 * abgeleitet und werden mit den Probe-Berichten echter Konsolen abgeglichen (unifi:probe).
 *
 * Snapshot:
 *  devices[]:  mac, name, type, model, serial, firmware, ip, online, ports[], neighbors[]
 *    ports[]:     idx, name, up, enabled, speed, media, poe_capable, poe_power, native_vlan, tagged_vlans[]
 *    neighbors[]: port_idx, chassis_id, port_id, port_desc, sys_name, mgmt_ip, via (lldp|uplink)
 *  clients[]:  mac, ip, hostname, sw_mac, sw_port, vlan, last_seen
 *  networks[]: id, name, vid, purpose, cidr, gateway, dhcp_enabled, dhcp_start, dhcp_end, dns, domain
 */
class UnifiMapper
{
    /** Netze ohne LAN-Bezug (kein VLAN am Switch-Port) */
    public const NON_LAN_PURPOSES = ['wan', 'remote-user-vpn', 'site-vpn', 'vpn-client', 'vpn-server', 'wireguard', 'openvpn'];

    /** Controller-API: type → Portflow-Gerätetyp */
    public const LEGACY_TYPES = [
        'usw' => 'switch', 'uap' => 'access_point', 'ugw' => 'gateway', 'udm' => 'gateway', 'uxg' => 'gateway',
        'ubb' => 'other', 'uck' => 'server', 'unvr' => 'storage', 'uph' => 'phone',
    ];

    // ---------------------------------------------------------------- Netze

    /** @return list<array> */
    public static function legacyNetworks(array $networkconf): array
    {
        $out = [];
        foreach ($networkconf as $n) {
            $purpose = (string) ($n['purpose'] ?? 'corporate');
            if (in_array($purpose, self::NON_LAN_PURPOSES, true) || empty($n['_id'])) {
                continue;
            }
            $vlanEnabled = (bool) ($n['vlan_enabled'] ?? ! empty($n['vlan']));
            $vid = $vlanEnabled && (int) ($n['vlan'] ?? 0) > 0 ? (int) $n['vlan'] : 1;
            [$cidr, $gateway] = self::subnet($n['ip_subnet'] ?? null);
            $dns = array_values(array_filter([$n['dhcpd_dns_1'] ?? null, $n['dhcpd_dns_2'] ?? null, $n['dhcpd_dns_3'] ?? null, $n['dhcpd_dns_4'] ?? null]));
            $out[] = [
                'id' => (string) $n['_id'],
                'name' => (string) ($n['name'] ?? "VLAN {$vid}"),
                'vid' => $vid,
                'purpose' => $purpose,
                'cidr' => $cidr,
                'gateway' => $gateway,
                'dhcp_enabled' => (bool) ($n['dhcpd_enabled'] ?? false),
                'dhcp_start' => $n['dhcpd_start'] ?? null,
                'dhcp_end' => $n['dhcpd_stop'] ?? null,
                'dns' => $dns ? implode(', ', $dns) : null,
                'domain' => ($n['domain_name'] ?? null) ?: null,
            ];
        }

        return $out;
    }

    /**
     * Controller-API rest/wlanconf → WLANs.
     * Sicherheit: security (open|wep|wpapsk|wpaeap), wpa_mode (wpa1|wpa2|auto), wpa3_support/wpa3_transition, wpa_enc (ccmp|tkip|auto).
     * VLAN über networkconf_id (neuere Versionen) bzw. vlan_enabled + vlan.
     *
     * @param  list<array>  $networks  Ergebnis von legacyNetworks (für networkconf_id → VLAN-ID)
     */
    public static function legacyWlans(array $wlanconf, array $networks): array
    {
        $vidOf = array_column($networks, 'vid', 'id');
        $guestNetworks = array_column(array_filter($networks, fn ($n) => ($n['purpose'] ?? null) === 'guest'), 'id');
        $out = [];
        foreach ($wlanconf as $w) {
            if (empty($w['_id']) || ! isset($w['name'])) {
                continue;
            }
            $security = match ((string) ($w['security'] ?? 'open')) {
                'wpapsk' => 'wpa_personal',
                'wpaeap' => 'wpa_enterprise',
                'wep' => 'wep',
                default => 'open',
            };
            $protocol = null;
            if (str_starts_with($security, 'wpa')) {
                $mode = (string) ($w['wpa_mode'] ?? 'wpa2');
                $protocol = match (true) {
                    ! empty($w['wpa3_support']) && ! empty($w['wpa3_transition']) => 'wpa2_wpa3',
                    ! empty($w['wpa3_support']) => 'wpa3',
                    $mode === 'wpa1' => 'wpa1',
                    $mode === 'auto' => 'wpa1', // „auto“ lässt WPA1 zu
                    default => 'wpa2',
                };
            }
            $networkId = $w['networkconf_id'] ?? null;
            $vid = $networkId && isset($vidOf[$networkId]) ? $vidOf[$networkId]
                : (! empty($w['vlan_enabled']) && (int) ($w['vlan'] ?? 0) > 0 ? (int) $w['vlan'] : null);
            $out[] = [
                'id' => (string) $w['_id'],
                'ssid' => (string) $w['name'],
                'security' => $security,
                'protocol' => $protocol,
                'encryption' => $protocol ? (strtolower((string) ($w['wpa_enc'] ?? 'ccmp')) ?: 'ccmp') : null,
                'is_guest' => ! empty($w['is_guest']) || ($networkId && in_array($networkId, $guestNetworks, true)),
                'client_isolation' => array_key_exists('l2_isolation', $w) ? (bool) $w['l2_isolation'] : null,
                'hidden' => (bool) ($w['hide_ssid'] ?? false),
                'enabled' => (bool) ($w['enabled'] ?? true),
                'band' => ($w['wlan_band'] ?? null) ?: null,
                'vid' => $vid,
            ];
        }

        return $out;
    }

    /** Offizielle API (ab Network 9.x): nur Name und VLAN-ID sicher vorhanden */
    public static function officialNetworks(array $networks): array
    {
        $out = [];
        foreach ($networks as $n) {
            if (empty($n['id']) || in_array(strtolower((string) ($n['purpose'] ?? $n['type'] ?? '')), self::NON_LAN_PURPOSES, true)) {
                continue;
            }
            $vid = (int) ($n['vlanId'] ?? $n['vlan'] ?? 1) ?: 1;
            [$cidr, $gateway] = self::subnet($n['ipSubnet'] ?? $n['subnet'] ?? null);
            $out[] = ['id' => (string) $n['id'], 'name' => (string) ($n['name'] ?? "VLAN {$vid}"), 'vid' => $vid, 'purpose' => null,
                'cidr' => $cidr, 'gateway' => $gateway, 'dhcp_enabled' => false, 'dhcp_start' => null, 'dhcp_end' => null, 'dns' => null, 'domain' => null];
        }

        return $out;
    }

    /** "10.0.10.1/24" → ["10.0.10.0/24", "10.0.10.1"] */
    public static function subnet(?string $value): array
    {
        if (! $value || ! preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($value), $m) || (int) $m[2] > 32) {
            return [null, null];
        }
        $prefix = (int) $m[2];
        $mask = $prefix === 0 ? 0 : (~0 << (32 - $prefix)) & 0xFFFFFFFF;
        $network = long2ip(ip2long($m[1]) & $mask);

        return ["{$network}/{$prefix}", $m[1] === $network ? null : $m[1]];
    }

    // ---------------------------------------------------------------- Geräte (Controller-API)

    /**
     * @param  array  $networks  Ergebnis von legacyNetworks()
     * @param  array  $portconf  rest/portconf (Port-Profile)
     */
    public static function legacyDevices(array $devices, array $networks, array $portconf): array
    {
        $vidOf = array_column($networks, 'vid', 'id');
        $profiles = collect($portconf)->keyBy('_id')->all();
        $out = [];
        foreach ($devices as $d) {
            $mac = Mac::normalize($d['mac'] ?? null);
            if (! $mac) {
                continue;
            }
            $ports = [];
            foreach ($d['port_table'] ?? [] as $p) {
                if (! isset($p['port_idx'])) {
                    continue;
                }
                [$native, $tagged] = self::legacyPortVlans($p, $profiles[$p['portconf_id'] ?? ''] ?? null, $vidOf);
                $ports[] = [
                    'idx' => (int) $p['port_idx'],
                    'name' => ($p['name'] ?? null) ?: null,
                    'up' => (bool) ($p['up'] ?? false),
                    'enabled' => (bool) ($p['enable'] ?? true),
                    'speed' => ! empty($p['up']) && ! empty($p['speed']) ? (int) $p['speed'] : null,
                    'media' => self::media($p['media'] ?? null),
                    'poe_capable' => (bool) ($p['port_poe'] ?? isset($p['poe_mode'])),
                    'poe_power' => isset($p['poe_power']) && is_numeric($p['poe_power']) ? round((float) $p['poe_power'], 2) : null,
                    'native_vlan' => $native,
                    'tagged_vlans' => $tagged,
                ];
            }

            $neighbors = [];
            foreach ($d['lldp_table'] ?? [] as $l) {
                $chassis = $l['chassis_id'] ?? null;
                $portIdx = $l['local_port_idx'] ?? null;
                if (! $chassis || $portIdx === null) {
                    continue;
                }
                $neighbors[] = [
                    'port_idx' => (int) $portIdx,
                    'chassis_id' => Mac::normalize($chassis) ?? (string) $chassis,
                    'port_id' => self::str($l['port_id'] ?? null),
                    'port_desc' => self::str($l['port_descr'] ?? $l['port_desc'] ?? null),
                    'sys_name' => self::str($l['system_name'] ?? $l['sys_name'] ?? $l['chassis_name'] ?? null),
                    'mgmt_ip' => self::str($l['management_address'] ?? $l['mgmt_addr'] ?? null),
                    'via' => 'lldp',
                ];
            }
            // Uplink aus Sicht des Controllers (auch für Geräte ohne LLDP, z. B. Access Points)
            $uplink = $d['uplink'] ?? [];
            $uplinkMac = Mac::normalize($uplink['uplink_mac'] ?? null);
            $uplinkPort = $uplink['port_idx'] ?? (count($ports) === 1 ? $ports[0]['idx'] : null);
            if ($uplinkMac && $uplinkPort !== null && ($uplink['type'] ?? 'wire') === 'wire'
                && ! collect($neighbors)->contains(fn ($n) => $n['chassis_id'] === $uplinkMac && $n['port_idx'] === (int) $uplinkPort)) {
                $neighbors[] = [
                    'port_idx' => (int) $uplinkPort,
                    'chassis_id' => $uplinkMac,
                    'port_id' => isset($uplink['uplink_remote_port']) ? (string) $uplink['uplink_remote_port'] : null,
                    'port_desc' => null,
                    'sys_name' => self::str($uplink['uplink_device_name'] ?? null),
                    'mgmt_ip' => null,
                    'via' => 'uplink',
                ];
            }

            $out[] = [
                'mac' => $mac,
                'name' => (string) (($d['name'] ?? null) ?: ($d['model'] ?? $mac)),
                'type' => self::LEGACY_TYPES[$d['type'] ?? ''] ?? 'other',
                'model' => self::str($d['model_name'] ?? $d['model'] ?? null),
                'serial' => self::str($d['serial'] ?? null),
                'firmware' => self::str($d['version'] ?? null),
                'ip' => self::str($d['ip'] ?? null),
                'online' => (int) ($d['state'] ?? 1) === 1,
                'ports' => $ports,
                'neighbors' => $neighbors,
            ];
        }

        return $out;
    }

    /**
     * VLANs eines Ports: Port-Override vor Profil. Zwei Modelle der Controller-Versionen:
     * neu: tagged_vlan_mgmt (auto|block_all|custom) mit excluded_networkconf_ids;
     * alt: Profil forward (all|native|customize|disabled) mit tagged_networkconf_ids.
     *
     * @return array{0: ?int, 1: list<int>}
     */
    public static function legacyPortVlans(array $port, ?array $profile, array $vidOf): array
    {
        $get = fn (string $key) => array_key_exists($key, $port) ? $port[$key] : ($profile[$key] ?? null);

        $forward = $get('forward');
        if ($forward === 'disabled') {
            return [null, []];
        }
        $nativeId = $get('native_networkconf_id');
        $native = $nativeId ? ($vidOf[$nativeId] ?? null) : ($vidOf ? 1 : null);

        $mode = $get('tagged_vlan_mgmt');
        $all = array_values(array_unique(array_values($vidOf)));
        if ($mode !== null) {
            $excluded = array_map(fn ($id) => $vidOf[$id] ?? null, (array) $get('excluded_networkconf_ids'));
            $tagged = match ($mode) {
                'block_all' => [],
                default => array_diff($all, $excluded),
            };
        } else {
            $tagged = match ($forward) {
                'native' => [],
                'customize' => array_map(fn ($id) => $vidOf[$id] ?? null, (array) $get('tagged_networkconf_ids')),
                default => $all, // „all“ bzw. keine Angabe
            };
        }
        $voice = $get('voice_networkconf_id');
        if ($voice && isset($vidOf[$voice])) {
            $tagged[] = $vidOf[$voice];
        }
        $tagged = array_values(array_unique(array_filter($tagged, fn ($v) => $v !== null && $v !== $native)));
        sort($tagged);

        return [$native, $tagged];
    }

    /** @return list<array> */
    public static function legacyClients(array $sta): array
    {
        $out = [];
        foreach ($sta as $c) {
            $mac = Mac::normalize($c['mac'] ?? null);
            $swMac = Mac::normalize($c['sw_mac'] ?? null);
            if (! $mac || ! $swMac || ! isset($c['sw_port']) || ($c['is_wired'] ?? true) === false) {
                continue;
            }
            $out[] = [
                'mac' => $mac,
                'ip' => self::str($c['ip'] ?? $c['last_ip'] ?? null),
                'hostname' => self::str(($c['name'] ?? null) ?: ($c['hostname'] ?? null)),
                'sw_mac' => $swMac,
                'sw_port' => (int) $c['sw_port'],
                'vlan' => isset($c['vlan']) && (int) $c['vlan'] > 0 ? (int) $c['vlan'] : null,
                'last_seen' => isset($c['last_seen']) && is_numeric($c['last_seen']) ? (int) $c['last_seen'] : null,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- Geräte (offizielle API)

    /**
     * @param  array  $list  v1/sites/{id}/devices
     * @param  array<string, array>  $details  Gerätedetails je ID (interfaces.ports[])
     */
    public static function officialDevices(array $list, array $details): array
    {
        $out = [];
        foreach ($list as $d) {
            $mac = Mac::normalize($d['macAddress'] ?? null);
            if (! $mac) {
                continue;
            }
            $detail = $details[$d['id'] ?? ''] ?? [];
            $ports = [];
            foreach ($detail['interfaces']['ports'] ?? [] as $p) {
                if (! isset($p['idx'])) {
                    continue;
                }
                $up = strtoupper((string) ($p['state'] ?? '')) === 'UP';
                $ports[] = [
                    'idx' => (int) $p['idx'],
                    'name' => ($p['name'] ?? null) ?: null,
                    'up' => $up,
                    'enabled' => strtoupper((string) ($p['state'] ?? '')) !== 'DISABLED',
                    'speed' => $up && ! empty($p['speedMbps']) ? (int) $p['speedMbps'] : null,
                    'media' => self::media($p['connector'] ?? null),
                    'poe_capable' => isset($p['poe']),
                    'poe_power' => null,
                    'native_vlan' => null,
                    'tagged_vlans' => null, // offizielle API liefert keine VLANs je Port: Ist-VLANs bleiben unverändert
                ];
            }
            // features: Liste ["switching", "accessPoint"] oder Objekt {"switching": {…}}
            $raw = (array) ($d['features'] ?? []);
            $features = array_map('strtolower', array_is_list($raw) ? array_filter($raw, 'is_string') : array_map('strval', array_keys($raw)));
            $out[] = [
                'mac' => $mac,
                'name' => (string) (($d['name'] ?? null) ?: ($d['model'] ?? $mac)),
                'type' => self::officialType($features, (string) ($d['model'] ?? '')),
                'model' => self::str($d['model'] ?? null),
                'serial' => self::str($detail['serialNumber'] ?? $d['serialNumber'] ?? null),
                'firmware' => self::str($detail['firmwareVersion'] ?? $d['firmwareVersion'] ?? null),
                'ip' => self::str($d['ipAddress'] ?? null),
                'online' => strtoupper((string) ($d['state'] ?? 'ONLINE')) === 'ONLINE',
                'ports' => $ports,
                'neighbors' => [],
            ];
        }

        return $out;
    }

    protected static function officialType(array $features, string $model): string
    {
        $model = strtoupper($model);
        if (in_array('gateway', $features, true) || preg_match('/^(UDM|UDR|UXG|UCG|USG|UDW|EFG)/', $model)) {
            return 'gateway';
        }
        if (in_array('switching', $features, true) && ! in_array('accesspoint', $features, true)) {
            return 'switch';
        }

        return in_array('accesspoint', $features, true) ? 'access_point' : (str_starts_with($model, 'USW') ? 'switch' : 'other');
    }

    // ---------------------------------------------------------------- Hilfen

    /** Medium/Stecker → Portflow-Porttyp */
    public static function media(?string $media): string
    {
        $media = strtoupper((string) $media);

        return match (true) {
            str_contains($media, 'QSFP') => 'qsfp',
            str_contains($media, 'SFP') => 'sfp',
            default => 'rj45',
        };
    }

    protected static function str(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
