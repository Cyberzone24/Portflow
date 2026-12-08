<?php

namespace Modules\Snmp\Services;

/** Teilbäume, die der Sensor je Modul liest (Standard-MIBs, numerisch) */
final class SnmpOids
{
    public const MODULES = [
        'interfaces' => 'Interfaces (IF-MIB)',
        'vlans' => 'VLANs (Q-BRIDGE-MIB)',
        'fdb' => 'MAC-Tabelle (FDB)',
        'arp' => 'ARP / Neighbor-Tabelle',
        'lldp' => 'LLDP-Nachbarn',
        'poe' => 'PoE (POWER-ETHERNET-MIB)',
        'entity' => 'Modell, Seriennummer, Stack (ENTITY-MIB)',
    ];

    public const WALKS = [
        'interfaces' => [
            'system' => '1.3.6.1.2.1.1',
            'ifDescr' => '1.3.6.1.2.1.2.2.1.2',
            'ifType' => '1.3.6.1.2.1.2.2.1.3',
            'ifSpeed' => '1.3.6.1.2.1.2.2.1.5',
            'ifPhysAddress' => '1.3.6.1.2.1.2.2.1.6',
            'ifAdminStatus' => '1.3.6.1.2.1.2.2.1.7',
            'ifOperStatus' => '1.3.6.1.2.1.2.2.1.8',
            'ifName' => '1.3.6.1.2.1.31.1.1.1.1',
            'ifHCInOctets' => '1.3.6.1.2.1.31.1.1.1.6',
            'ifHCOutOctets' => '1.3.6.1.2.1.31.1.1.1.10',
            'ifHighSpeed' => '1.3.6.1.2.1.31.1.1.1.15',
            'ifAlias' => '1.3.6.1.2.1.31.1.1.1.18',
            'ipAdEntIfIndex' => '1.3.6.1.2.1.4.20.1.2',
            'basePortIfIndex' => '1.3.6.1.2.1.17.1.4.1.2',
        ],
        'vlans' => [
            'pvid' => '1.3.6.1.2.1.17.7.1.4.5.1.1',
            'vlanEgress' => '1.3.6.1.2.1.17.7.1.4.2.1.4',
            'vlanUntagged' => '1.3.6.1.2.1.17.7.1.4.2.1.5',
            'vlanName' => '1.3.6.1.2.1.17.7.1.4.3.1.1',
        ],
        'fdb' => [
            'qFdbPort' => '1.3.6.1.2.1.17.7.1.2.2.1.2',
            'qFdbStatus' => '1.3.6.1.2.1.17.7.1.2.2.1.3',
            'dFdbPort' => '1.3.6.1.2.1.17.4.3.1.2',
        ],
        'arp' => [
            'ipNetToMedia' => '1.3.6.1.2.1.4.22.1.2',
            'ipNetToPhysical' => '1.3.6.1.2.1.4.35.1.4',
        ],
        'lldp' => [
            'lldpLocPortIdSubtype' => '1.0.8802.1.1.2.1.3.7.1.2',
            'lldpLocPortId' => '1.0.8802.1.1.2.1.3.7.1.3',
            'lldpRemChassisIdSubtype' => '1.0.8802.1.1.2.1.4.1.1.4',
            'lldpRemChassisId' => '1.0.8802.1.1.2.1.4.1.1.5',
            'lldpRemPortIdSubtype' => '1.0.8802.1.1.2.1.4.1.1.6',
            'lldpRemPortId' => '1.0.8802.1.1.2.1.4.1.1.7',
            'lldpRemPortDesc' => '1.0.8802.1.1.2.1.4.1.1.8',
            'lldpRemSysName' => '1.0.8802.1.1.2.1.4.1.1.9',
            'lldpRemManAddr' => '1.0.8802.1.1.2.1.4.2.1.3',
        ],
        'poe' => [
            'pethDetection' => '1.3.6.1.2.1.105.1.1.1.6',
        ],
        'entity' => [
            'entClass' => '1.3.6.1.2.1.47.1.1.1.1.5',
            'entName' => '1.3.6.1.2.1.47.1.1.1.1.7',
            'entSoftwareRev' => '1.3.6.1.2.1.47.1.1.1.1.10',
            'entSerial' => '1.3.6.1.2.1.47.1.1.1.1.11',
            'entModel' => '1.3.6.1.2.1.47.1.1.1.1.13',
        ],
    ];

    /** @return array<string, string> Name → OID für die gewählten Module (Interfaces immer) */
    public static function walks(?array $modules = null): array
    {
        $modules = array_values(array_unique(array_merge(['interfaces'], $modules ?? array_keys(self::MODULES))));

        return array_merge(...array_map(fn ($m) => self::WALKS[$m] ?? [], $modules));
    }
}
