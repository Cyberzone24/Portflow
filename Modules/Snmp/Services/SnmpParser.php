<?php

namespace Modules\Snmp\Services;

use App\Support\Mac;

/**
 * Rohdaten des Sensors (je Teilbaum Zeilen [Suffix, Typ, Wert]; Typ i = Zahl, x = Hex, s = Text, o = OID, a = IPv4)
 * in einen herstellerneutralen Snapshot übersetzen:
 *
 * system, chassis[], interfaces[ifIndex], vlans[ifIndex] = {native, tagged[]}, vlan_names[vid], fdb[] = {mac, vlan, if_index},
 * arp[ip] = mac, neighbors[] = {if_index, chassis_id, port_id, port_desc, sys_name, mgmt_ip}, poe[ifIndex] = Status
 */
final class SnmpParser
{
    /** ifType: ethernetCsmacd, iso88023Csmacd, fastEther, fastEtherFX, gigabitEthernet */
    private const PHYSICAL_TYPES = [6, 7, 62, 69, 117];

    /** ifType: propVirtual, l2vlan, l3ipvlan, tunnel, ieee8023adLag, bridge, propMultiplexor */
    private const VIRTUAL_TYPES = [53, 54, 131, 135, 136, 161, 209];

    private const SYSTEM_NAMES = '/^(null|inloopback|loopback|lo\d*$|cpu|console|aux|stackport|stack-port|dummy)/i';

    private const VIRTUAL_NAMES = '/^(vlan|vlanif|vl\d|tunnel|tun\d|nve|vbdif|bdif|bridge|br\d|br-|bond|eth-trunk|port-channel|po\d|lag|trk|bagg|ae\d|sit\d|veth|docker|virbr|wlan|ath\d|switch\d)/i';

    private const MGMT_NAMES = '/^(meth|mgmt|management|me\d|fxp\d|oob)/i';

    private const POE = [1 => 'disabled', 2 => 'searching', 3 => 'delivering', 4 => 'fault', 5 => 'test', 6 => 'fault'];

    /** @var array<string, array<string, array{0: string, 1: mixed}>> */
    private array $w = [];

    public function parse(array $walks): array
    {
        $this->w = [];
        foreach ($walks as $name => $rows) {
            if (! is_string($name) || ! is_array($rows)) {
                continue;
            }
            foreach (array_slice($rows, 0, 100000) as $row) {
                if (is_array($row) && count($row) === 3 && is_string($row[0]) && preg_match('/^[\d.]*$/', $row[0]) && in_array($row[1], ['i', 'x', 's', 'o', 'a'], true)) {
                    $this->w[$name][$row[0]] = [$row[1], $row[2]];
                }
            }
        }

        $interfaces = $this->interfaces();
        $bridge = $this->bridgePorts($interfaces);

        return [
            'system' => $this->system(),
            'chassis' => $this->chassis(),
            'interfaces' => $interfaces,
            'vlans' => $this->vlans($bridge),
            'vlan_names' => $this->vlanNames(),
            'fdb' => $this->fdb($bridge),
            'arp' => $this->arp(),
            'neighbors' => $this->neighbors($interfaces, $bridge),
            'poe' => $this->poe($interfaces, $bridge),
        ];
    }

    // ---------------------------------------------------------------- Werte

    private function int(string $walk, string $suffix): ?int
    {
        $v = $this->w[$walk][$suffix] ?? null;

        return $v && $v[0] === 'i' && is_numeric($v[1]) ? (int) $v[1] : null;
    }

    private function text(string $walk, string $suffix): ?string
    {
        $v = $this->w[$walk][$suffix] ?? null;

        return $v ? self::decode($v) : null;
    }

    /** Text aus Hex (Steuerzeichen und Null-Bytes am Ende entfernt); nicht druckbare Werte bleiben null */
    public static function decode(array $v): ?string
    {
        [$type, $value] = $v;
        if ($type === 'x') {
            if (! is_string($value) || ! ctype_xdigit($value) || strlen($value) % 2) {
                return null;
            }
            $value = rtrim((string) hex2bin($value), "\0");
            if (! mb_check_encoding($value, 'UTF-8')) {
                $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
            }
            if (preg_match('/[\x00-\x08\x0e-\x1f]/', $value)) {
                return null;
            }
        } elseif (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 500);
    }

    private function hex(string $walk, string $suffix): ?string
    {
        $v = $this->w[$walk][$suffix] ?? null;

        return $v && $v[0] === 'x' && is_string($v[1]) && ctype_xdigit($v[1].'0') ? strtolower($v[1]) : null;
    }

    private static function macFromHex(?string $hex): ?string
    {
        return $hex !== null && strlen($hex) === 12 && $hex !== '000000000000' ? Mac::normalize($hex) : null;
    }

    /** MAC aus den letzten sechs Bestandteilen eines Index */
    private static function macFromIndex(array $parts): ?string
    {
        if (count($parts) < 6) {
            return null;
        }
        $hex = implode('', array_map(fn ($p) => str_pad(dechex((int) $p % 256), 2, '0', STR_PAD_LEFT), array_slice($parts, -6)));

        return self::macFromHex($hex);
    }

    // ---------------------------------------------------------------- System und Chassis

    private function system(): array
    {
        $oid = $this->w['system']['2.0'] ?? null;

        return [
            'name' => $this->text('system', '5.0'),
            'descr' => $this->text('system', '1.0'),
            'object_id' => $oid && $oid[0] === 'o' ? (string) $oid[1] : null,
            'uptime' => $this->int('system', '3.0'),
            'location' => $this->text('system', '6.0'),
        ];
    }

    /** Chassis (entPhysicalClass 3) in Index-Reihenfolge = Stack-Mitglieder; Firmware notfalls aus einem Modul */
    private function chassis(): array
    {
        $chassis = [];
        $firmware = null;
        $indexes = array_keys($this->w['entClass'] ?? []);
        sort($indexes, SORT_NUMERIC);
        foreach ($indexes as $idx) {
            $class = $this->int('entClass', (string) $idx);
            $rev = $this->text('entSoftwareRev', (string) $idx);
            if ($class === 3) {
                $chassis[] = [
                    'index' => (int) $idx, 'name' => $this->text('entName', (string) $idx), 'model' => $this->text('entModel', (string) $idx),
                    'serial' => $this->text('entSerial', (string) $idx), 'firmware' => $rev,
                ];
            } elseif ($rev && in_array($class, [9, 10, 11], true)) {
                $firmware ??= $rev;
            }
        }

        return array_map(fn ($c) => ['firmware' => $c['firmware'] ?? $firmware] + $c, $chassis);
    }

    // ---------------------------------------------------------------- Interfaces

    private function interfaces(): array
    {
        $indexes = array_unique(array_merge(array_keys($this->w['ifDescr'] ?? []), array_keys($this->w['ifName'] ?? []), array_keys($this->w['ifType'] ?? [])));
        $indexes = array_values(array_filter($indexes, fn ($i) => ctype_digit((string) $i)));
        sort($indexes, SORT_NUMERIC);

        $ips = [];
        foreach ($this->w['ipAdEntIfIndex'] ?? [] as $ip => [$type, $ifIndex]) {
            if ($type === 'i' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ips[(int) $ifIndex][] = $ip;
            }
        }

        $result = [];
        foreach ($indexes as $i) {
            $s = (string) $i;
            $name = $this->text('ifName', $s) ?? $this->text('ifDescr', $s) ?? "ifIndex {$i}";
            $descr = $this->text('ifDescr', $s);
            $type = $this->int('ifType', $s);
            $high = $this->int('ifHighSpeed', $s);
            $speed = $high ?: (($bps = $this->int('ifSpeed', $s)) ? intdiv($bps, 1_000_000) : null);
            $in = $this->int('ifHCInOctets', $s);
            $out = $this->int('ifHCOutOctets', $s);
            $result[(int) $i] = [
                'index' => (int) $i,
                'name' => mb_substr($name, 0, 255),
                'descr' => $descr,
                'alias' => $this->text('ifAlias', $s),
                'type' => $type,
                'class' => self::classify($name, $descr, $type),
                'mac' => self::macFromHex($this->hex('ifPhysAddress', $s)),
                'admin' => self::status($this->int('ifAdminStatus', $s)),
                'oper' => self::status($this->int('ifOperStatus', $s)),
                'speed' => $speed ?: null,
                'octets' => $in === null && $out === null ? null : (int) $in + (int) $out,
                'ips' => $ips[(int) $i] ?? [],
                'unit' => self::unit($name),
            ];
        }

        return $result;
    }

    private static function status(?int $value): ?string
    {
        return match ($value) {
            1 => 'up', 2 => 'down', 3 => 'testing', 5 => 'dormant', 7 => 'down', null => null, default => 'down',
        };
    }

    /** physical (Port), mgmt (Management-Port), virtual (VLAN-Interface, LAG, Tunnel …) oder system (Loopback, NULL, CPU …) */
    public static function classify(string $name, ?string $descr, ?int $type): string
    {
        $label = trim($name) !== '' ? $name : (string) $descr;
        if (preg_match(self::SYSTEM_NAMES, $label) || $type === 24) {
            return 'system';
        }
        if (preg_match(self::VIRTUAL_NAMES, $label) || in_array($type, self::VIRTUAL_TYPES, true)) {
            return 'virtual';
        }
        if (in_array($type, self::PHYSICAL_TYPES, true) || $type === null) {
            return preg_match(self::MGMT_NAMES, $label) ? 'mgmt' : 'physical';
        }

        return 'system';
    }

    /** Stack-Mitglied bzw. Slot aus „GigabitEthernet1/0/24“ (erste von drei Zahlen) */
    public static function unit(string $name): ?int
    {
        return preg_match('#^[A-Za-z\- ]*(\d+)/(\d+)/(\d+)(?:[:.]\d+)?$#', trim($name), $m) ? (int) $m[1] : null;
    }

    /** Bridge-Port → ifIndex (ohne BRIDGE-MIB gilt Bridge-Port = ifIndex) */
    private function bridgePorts(array $interfaces): array
    {
        $map = [];
        foreach ($this->w['basePortIfIndex'] ?? [] as $port => [$type, $ifIndex]) {
            if ($type === 'i' && ctype_digit((string) $port) && isset($interfaces[(int) $ifIndex])) {
                $map[(int) $port] = (int) $ifIndex;
            }
        }

        return $map ?: array_combine(array_keys($interfaces), array_keys($interfaces));
    }

    // ---------------------------------------------------------------- VLANs

    private function vlans(array $bridge): array
    {
        if (empty($this->w['pvid']) && empty($this->w['vlanEgress'])) {
            return [];
        }
        $result = [];
        foreach ($this->w['pvid'] ?? [] as $port => [$type, $vid]) {
            if ($type === 'i' && isset($bridge[(int) $port]) && $vid >= 1 && $vid <= 4094) {
                $result[$bridge[(int) $port]] = ['native' => (int) $vid, 'untagged' => [], 'tagged' => []];
            }
        }
        foreach (['vlanEgress' => 'egress', 'vlanUntagged' => 'untagged'] as $walk => $key) {
            foreach ($this->w[$walk] ?? [] as $suffix => $_) {
                $parts = explode('.', (string) $suffix);
                $vid = (int) end($parts);
                if ($vid < 1 || $vid > 4094) {
                    continue;
                }
                foreach (self::portList($this->hex($walk, (string) $suffix)) as $port) {
                    if (isset($bridge[$port])) {
                        $result[$bridge[$port]] ??= ['native' => null, 'untagged' => [], 'tagged' => []];
                        $result[$bridge[$port]][$key === 'egress' ? 'tagged' : 'untagged'][] = $vid;
                    }
                }
            }
        }

        foreach ($result as $ifIndex => $v) {
            $untagged = array_values(array_unique($v['untagged']));
            $native = $v['native'];
            // PVID gilt nur, wenn er auch ausgehend untagged ist bzw. keine Bitmaps vorliegen
            if ($native !== null && $untagged && ! in_array($native, $untagged, true)) {
                $native = count($untagged) === 1 ? $untagged[0] : $native;
            } elseif ($native === null && count($untagged) === 1) {
                $native = $untagged[0];
            }
            $tagged = array_values(array_diff(array_unique($v['tagged']), $untagged, [$native]));
            sort($tagged);
            $result[$ifIndex] = ['native' => $native, 'tagged' => $tagged];
        }
        ksort($result);

        return $result;
    }

    /** PortList-Bitmap: Byte 0, höchstes Bit = Port 1 */
    public static function portList(?string $hex): array
    {
        $ports = [];
        foreach (str_split((string) $hex, 2) as $byteIndex => $byte) {
            if ($byte === '' || strlen($byte) !== 2) {
                continue;
            }
            $bits = hexdec($byte);
            for ($bit = 0; $bit < 8; $bit++) {
                if ($bits & (0x80 >> $bit)) {
                    $ports[] = $byteIndex * 8 + $bit + 1;
                }
            }
        }

        return $ports;
    }

    private function vlanNames(): array
    {
        $names = [];
        foreach ($this->w['vlanName'] ?? [] as $vid => $v) {
            if (ctype_digit((string) $vid) && ($name = self::decode($v))) {
                $names[(int) $vid] = mb_substr($name, 0, 100);
            }
        }
        ksort($names);

        return $names;
    }

    // ---------------------------------------------------------------- MAC- und ARP-Tabellen

    private function fdb(array $bridge): array
    {
        $entries = [];
        foreach ($this->w['qFdbPort'] ?? [] as $suffix => [$type, $port]) {
            $parts = explode('.', (string) $suffix);
            $status = $this->int('qFdbStatus', (string) $suffix);
            if ($type !== 'i' || count($parts) !== 7 || ($status !== null && $status !== 3) || ! isset($bridge[(int) $port])) {
                continue; // nur gelernte Einträge (3), nicht eigene MACs des Switches
            }
            $mac = self::macFromIndex($parts);
            $fid = (int) $parts[0];
            if ($mac) {
                $entries["{$mac}|{$fid}"] = ['mac' => $mac, 'vlan' => $fid >= 1 && $fid <= 4094 ? $fid : null, 'if_index' => $bridge[(int) $port]];
            }
        }
        if (! $entries) {
            foreach ($this->w['dFdbPort'] ?? [] as $suffix => [$type, $port]) {
                $parts = explode('.', (string) $suffix);
                if ($type === 'i' && count($parts) === 6 && isset($bridge[(int) $port]) && ($mac = self::macFromIndex($parts))) {
                    $entries[$mac] = ['mac' => $mac, 'vlan' => null, 'if_index' => $bridge[(int) $port]];
                }
            }
        }

        return array_values($entries);
    }

    private function arp(): array
    {
        $arp = [];
        foreach ($this->w['ipNetToMedia'] ?? [] as $suffix => $_) {
            $parts = explode('.', (string) $suffix);
            $ip = implode('.', array_slice($parts, -4));
            if (count($parts) === 5 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ($mac = self::macFromHex($this->hex('ipNetToMedia', (string) $suffix)))) {
                $arp[$ip] = $mac;
            }
        }
        foreach ($this->w['ipNetToPhysical'] ?? [] as $suffix => $_) {
            // ifIndex.Adresstyp.Länge.Adresse (InetAddress mit Längenpräfix)
            $parts = array_map('intval', explode('.', (string) $suffix));
            if (count($parts) < 4 || $parts[2] !== count($parts) - 3) {
                continue;
            }
            $bytes = array_slice($parts, 3);
            $ip = match (true) {
                $parts[1] === 1 && count($bytes) === 4 => implode('.', $bytes),
                $parts[1] === 2 && count($bytes) === 16 => inet_ntop(pack('C*', ...$bytes)) ?: null,
                default => null,
            };
            if ($ip && ! isset($arp[$ip]) && ! str_starts_with($ip, 'fe80:') && ($mac = self::macFromHex($this->hex('ipNetToPhysical', (string) $suffix)))) {
                $arp[$ip] = $mac;
            }
        }

        return $arp;
    }

    // ---------------------------------------------------------------- LLDP und PoE

    private function neighbors(array $interfaces, array $bridge): array
    {
        $byName = [];
        $byMac = [];
        foreach ($interfaces as $idx => $i) {
            foreach (array_filter([$i['name'], $i['descr'], $i['alias']]) as $label) {
                $byName[mb_strtolower($label)] ??= $idx;
            }
            if ($i['mac']) {
                $byMac[$i['mac']] ??= $idx;
            }
        }
        $local = function (int $portNum) use ($interfaces, $bridge, $byName, $byMac): ?int {
            $subtype = $this->int('lldpLocPortIdSubtype', (string) $portNum);
            if ($subtype === 3 && ($mac = self::macFromHex($this->hex('lldpLocPortId', (string) $portNum)))) {
                return $byMac[$mac] ?? null;
            }
            if (($id = $this->text('lldpLocPortId', (string) $portNum)) && isset($byName[mb_strtolower($id)])) {
                return $byName[mb_strtolower($id)];
            }

            return $bridge[$portNum] ?? (isset($interfaces[$portNum]) ? $portNum : null);
        };

        $mgmt = [];
        foreach ($this->w['lldpRemManAddr'] ?? [] as $suffix => $_) {
            $parts = array_map('intval', explode('.', (string) $suffix));
            // timeMark.localPort.remIndex.addrSubtype.addrLen.addr…
            if (count($parts) === 9 && $parts[3] === 1 && $parts[4] === 4) {
                $mgmt["{$parts[1]}.{$parts[2]}"] ??= implode('.', array_slice($parts, 5));
            }
        }

        $result = [];
        foreach ($this->w['lldpRemChassisId'] ?? [] as $suffix => $chassis) {
            $parts = explode('.', (string) $suffix);
            if (count($parts) !== 3) {
                continue;
            }
            $ifIndex = $local((int) $parts[1]);
            if ($ifIndex === null) {
                continue;
            }
            $key = "{$parts[1]}.{$parts[2]}";
            $chassisId = $this->identifier($chassis, $this->int('lldpRemChassisIdSubtype', (string) $suffix), 4, 5);
            $portId = isset($this->w['lldpRemPortId'][$suffix]) ? $this->identifier($this->w['lldpRemPortId'][$suffix], $this->int('lldpRemPortIdSubtype', (string) $suffix), 3, 4) : null;
            if (! $chassisId) {
                continue;
            }
            $result[] = [
                'if_index' => $ifIndex, 'chassis_id' => $chassisId, 'port_id' => $portId ?? '',
                'port_desc' => $this->text('lldpRemPortDesc', (string) $suffix), 'sys_name' => $this->text('lldpRemSysName', (string) $suffix),
                'mgmt_ip' => $mgmt[$key] ?? null,
            ];
        }

        return $result;
    }

    /**
     * LLDP-Kennung je Subtyp: MAC (Chassis 4, Port 3), Netzadresse (Chassis 5, Port 4), sonst Text oder Hex.
     * Ohne Subtyp gelten 6 nicht druckbare Bytes als MAC (6 druckbare Bytes wie „Port 8“ nicht).
     */
    private function identifier(array $value, ?int $subtype, int $macSubtype, int $netSubtype): ?string
    {
        $hex = $value[0] === 'x' && is_string($value[1]) ? strtolower($value[1]) : null;
        $isMac = $subtype === $macSubtype || ($subtype === null && self::decode($value) === null);
        if ($hex !== null && strlen($hex) === 12 && $isMac && ($mac = self::macFromHex($hex))) {
            return $mac;
        }
        if ($hex !== null && $subtype === $netSubtype && str_starts_with($hex, '01') && strlen($hex) === 10) {
            return implode('.', array_map('hexdec', str_split(substr($hex, 2), 2)));
        }

        return self::decode($value) ?? ($hex !== null && $hex !== '' ? $hex : null);
    }

    /**
     * pethPsePortDetectionStatus (Gruppe.Port) einem Interface zuordnen. Die MIB legt die Zuordnung nicht fest:
     * Gruppe = Stack-Mitglied/Slot und Port = n-ter Ethernet-Port dieses Mitglieds, sonst Port = Bridge-Port.
     */
    private function poe(array $interfaces, array $bridge): array
    {
        $byUnit = [];
        foreach ($interfaces as $idx => $i) {
            if ($i['class'] === 'physical') {
                $byUnit[$i['unit'] ?? 0][] = $idx;
            }
        }
        $units = array_keys($byUnit);
        $offset = $units && min($units) === 0 ? 1 : 0;

        $result = [];
        foreach ($this->w['pethDetection'] ?? [] as $suffix => [$type, $status]) {
            $parts = explode('.', (string) $suffix);
            if ($type !== 'i' || count($parts) !== 2) {
                continue;
            }
            [$group, $port] = array_map('intval', $parts);
            $unitPorts = $byUnit[$group - $offset] ?? (count($byUnit) === 1 ? reset($byUnit) : null);
            $ifIndex = $unitPorts[$port - 1] ?? ($bridge[$port] ?? null);
            if ($ifIndex !== null) {
                $result[$ifIndex] = self::POE[(int) $status] ?? 'unknown';
            }
        }
        ksort($result);

        return $result;
    }
}
