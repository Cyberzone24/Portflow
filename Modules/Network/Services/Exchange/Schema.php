<?php

namespace Modules\Network\Services\Exchange;

use Modules\Network\Services\CustomFields;

/**
 * Spalten für Import und Export der Netzwerkdoku je Kunde. Verweise laufen über sprechende Schlüssel
 * (Ortspfad, Gerätename, Portname, VLAN-ID), damit Dateien lesbar bleiben und sich zwischen Kunden oder
 * Installationen übertragen lassen. Die Spalte „id“ ist optional und hat Vorrang, wenn sie zum Kunden passt.
 */
final class Schema
{
    public const FORMAT = 'portflow-network';

    public const VERSION = 1;

    /** Reihenfolge = Abhängigkeiten beim Import */
    public const ENTITIES = [
        'locations' => [
            'label' => 'Orte',
            'columns' => [
                'id' => 'UUID (optional, zum Aktualisieren)',
                'site' => 'Standort (Name); leer = Hauptstandort',
                'path' => 'Pfad, z. B. „Haus A / 1. OG / Serverraum“; die Ebene darüber muss es geben',
                'type' => 'building, floor, room oder rack',
                'status' => 'active, deactivated, offline, unused',
                'rack_units' => 'Rack: Höhe in HE',
                'max_load_kg' => 'Rack: Traglast',
                'floor_area_m2' => 'Raum: Fläche',
                'width_cm' => 'Breite in cm (Rack, Raum für die 3D-Ansicht)',
                'depth_cm' => 'Tiefe in cm',
                'pos_x_cm' => 'Rack: Lage im Raum, x in cm',
                'pos_y_cm' => 'Rack: Lage im Raum, y in cm',
                'rotation' => 'Rack: Drehung in Grad (0 = Front nach vorn)',
                'description' => 'Beschreibung',
            ],
            'example' => ['', '', 'Haus A / EG / Technik', 'room', 'active', '', '', '12', '400', '300', '', '', '', ''],
        ],
        'vlans' => [
            'label' => 'VLANs',
            'columns' => [
                'id' => 'UUID (optional)',
                'site' => 'Standort (Name); leer = kundenweit',
                'vid' => 'VLAN-ID 1–4094',
                'name' => 'Name',
                'description' => 'Beschreibung',
                'color' => 'Farbe #rrggbb',
            ],
            'example' => ['', '', '20', 'Clients', '', '#22c55e'],
        ],
        'ip_ranges' => [
            'label' => 'IP-Bereiche',
            'columns' => [
                'id' => 'UUID (optional)',
                'site' => 'Standort (Name)',
                'vlan' => 'VLAN-ID',
                'name' => 'Name',
                'cidr' => 'Netz, z. B. 192.168.20.0/24',
                'gateway' => 'Gateway',
                'dns_servers' => 'DNS-Server, mit Komma getrennt',
                'dns_zone' => 'DNS-Zone',
                'dhcp_server' => 'DHCP-Server',
                'dhcp_start' => 'DHCP-Bereich von',
                'dhcp_end' => 'DHCP-Bereich bis',
            ],
            'example' => ['', '', '20', 'Clients', '192.168.20.0/24', '192.168.20.1', '192.168.20.1', 'firma.local', '', '192.168.20.100', '192.168.20.199'],
        ],
        'wlans' => [
            'label' => 'WLANs',
            'columns' => [
                'id' => 'UUID (optional)',
                'site' => 'Standort (Name)',
                'vlan' => 'VLAN-ID',
                'ssid' => 'SSID',
                'security' => 'open, wep, wpa_personal, wpa_enterprise',
                'protocol' => 'wpa1, wpa2, wpa3, wpa2_wpa3',
                'encryption' => 'ccmp, tkip, auto',
                'is_guest' => 'Gastnetz (ja/nein)',
                'client_isolation' => 'Client-Isolation (ja/nein)',
                'hidden' => 'Versteckt (ja/nein)',
                'enabled' => 'Aktiv (ja/nein)',
                'description' => 'Beschreibung',
            ],
            'example' => ['', '', '30', 'Gast', 'wpa_personal', 'wpa2_wpa3', 'ccmp', 'ja', 'ja', 'nein', 'ja', ''],
        ],
        'devices' => [
            'label' => 'Geräte',
            'columns' => [
                'id' => 'UUID (optional)',
                'site' => 'Standort (Name), falls ohne Ort',
                'location' => 'Ortspfad',
                'name' => 'Name (je Kunde eindeutig, sonst id angeben)',
                'type' => 'Gerätetyp, z. B. switch, patchpanel, net_outlet',
                'status' => 'active, deactivated, offline, unused',
                'manufacturer' => 'Hersteller',
                'model' => 'Modell',
                'serial' => 'Seriennummer',
                'asset_tag' => 'Inventarnummer',
                'mac_address' => 'MAC',
                'mgmt_ip' => 'Management-IP',
                'firmware' => 'Firmware',
                'rack_position' => 'Rack: unterste HE',
                'rack_units' => 'Rack: Höhe in HE',
                'weight_kg' => 'Gewicht',
                'power_w' => 'Leistungsaufnahme in W',
                'phase' => 'Phase: L1, L2, L3 oder 3P (USV/PDU)',
                'stack_group' => 'Stack',
                'stack_unit' => 'Stack-Einheit',
                'description' => 'Beschreibung',
            ],
            'example' => ['', '', 'Haus A / EG / Technik', 'SW-EG-01', 'switch', 'active', 'Huawei', 'S5735', '', '', '', '10.0.0.2', '', '', '', '', '45', '', '', '', ''],
        ],
        'ports' => [
            'label' => 'Ports',
            'columns' => [
                'id' => 'UUID (optional)',
                'device' => 'Gerätename',
                'name' => 'Portname',
                'sort' => 'Reihenfolge',
                'type' => 'rj45, sfp, …',
                'status' => 'active, deactivated, offline, unused',
                'poe' => 'PoE (ja/nein)',
                'coupling' => 'Durchreiche (ja/nein)',
                'description' => 'Beschreibung',
                'expected_vlans' => 'Soll-VLANs, z. B. „10u 20t 30t“ (u = untagged, t = tagged)',
                'expected_speed' => 'Soll-Geschwindigkeit in Mbit/s',
                'expected_ip' => 'Soll-IP',
                'expected_hostname' => 'Soll-Hostname',
                'expected_dhcp' => 'Soll-DHCP (ja/nein)',
            ],
            'example' => ['', 'SW-EG-01', 'GE0/0/1', '1', 'rj45', 'active', 'ja', 'nein', '', '20u', '1000', '', '', ''],
        ],
        'connections' => [
            'label' => 'Verbindungen',
            'columns' => [
                'id' => 'UUID (optional)',
                'a_device' => 'Ist: Gerät A (leer = nur geplant)',
                'a_port' => 'Ist: Port A',
                'b_device' => 'Ist: Gerät B',
                'b_port' => 'Ist: Port B',
                'expected_a_device' => 'Soll: Gerät A (leer = nicht dokumentiert, nur beobachtet)',
                'expected_a_port' => 'Soll: Port A',
                'expected_b_device' => 'Soll: Gerät B',
                'expected_b_port' => 'Soll: Port B',
                'cable_name' => 'Kabelbezeichnung',
                'cable_type' => 'Kabeltyp, z. B. Cat 6a',
                'length_m' => 'Länge in m',
                'crossover' => 'Crossover (ja/nein)',
                'speed' => 'Geschwindigkeit in Mbit/s',
                'group' => 'Gruppe',
                'status' => 'active, deactivated, offline, unused',
                'description' => 'Beschreibung',
            ],
            'example' => ['', 'PP-A1', '01', 'SW-EG-01', 'GE0/0/1', 'PP-A1', '01', 'SW-EG-01', 'GE0/0/1', 'K-0001', 'Cat 6a', '2', 'nein', '', '', 'active', ''],
        ],
    ];

    /** Bereiche mit eigenen Feldern (#59) → Objektart der Felddefinition */
    public const CUSTOM_ENTITIES = ['locations' => 'location', 'devices' => 'device', 'ports' => 'port', 'connections' => 'connection'];

    public const CUSTOM_PREFIX = 'custom.';

    /** Feste Spalten, mit Kunde zusätzlich die eigenen Felder als „custom.<schlüssel>“ */
    public static function columns(string $entity, ?string $customerId = null): array
    {
        return [...array_keys(self::ENTITIES[$entity]['columns']), ...($customerId ? self::customColumns($entity, $customerId) : [])];
    }

    public static function customColumns(string $entity, string $customerId): array
    {
        $kind = self::CUSTOM_ENTITIES[$entity] ?? null;

        return $kind ? CustomFields::definitions($kind, $customerId)->map(fn ($f) => self::CUSTOM_PREFIX.$f->key)->all() : [];
    }

    /** Für die Oberfläche und die API-Doku */
    public static function describe(): array
    {
        return collect(self::ENTITIES)->map(fn ($e, $key) => [
            'entity' => $key,
            'label' => __($e['label']),
            'columns' => collect($e['columns'])->map(fn ($text, $name) => ['name' => $name, 'description' => __($text)])->values(),
            'example' => array_combine(array_keys($e['columns']), $e['example']),
        ])->values()->all();
    }
}
