<?php

/*
 * Automation (DEV includes/core/automation.json): Geräteprofile und Vorlagen.
 *
 * Profil: wie eine CLI-Sitzung abläuft (Prompt, Konfigurationsmodus, Commit, Speichern, Rückfragen, Fehlermuster).
 * Vorlage: Befehle je Profilfamilie mit {{variablen}}. Eine Zeile, die eine leere Variable enthält, entfällt
 * (z. B. optionale PVID). Rückbau-Befehle werden nur erzeugt, wenn alle in „rollback_requires“ genannten
 * Variablen bekannt sind (Ist-Werte des Ports aus UniFi/SNMP: prev_vlan_id, prev_admin_up, prev_admin_down).
 *
 * Eigene Profile/Vorlagen: diese Datei per config:publish überschreiben oder AUTOMATION_* setzen.
 */

$huaweiConfirm = [
    // save: „Are you sure to continue?[Y/N]:“, Zwei-Phasen-Commit beim Verlassen: „[Y(yes)/N(no)/C(cancel)]:“
    ['\[Y(?:\(yes\))?/N(?:\(no\))?(?:/C\(cancel\))?\]:?\s*$', 'Y'],
];

return [
    'timeout' => (int) env('AUTOMATION_TIMEOUT', 20),          // Sekunden je Befehl bis zum Prompt
    'default_strategy' => env('AUTOMATION_STRATEGY', 'stop'),

    'strategies' => [
        'stop' => 'Beim ersten Fehler anhalten',
        'rollback' => 'Anhalten und bereits ausgeführte Änderungen zurückbauen',
        'continue' => 'Alle ausführen, Fehler melden',
    ],

    // Beschreibung am Switch-Port (DEV „description_convention“), maschinenlesbar mit festem Präfix
    'description_convention' => env('AUTOMATION_DESCRIPTION', 'PF|{{patch}}|{{outlet}}|{{remote}}'),
    'description_max' => 80,

    /*
     * Konfigurationssicherung (#53): nächtlich für alle SSH-Zugänge mit „backup“, neue Version nur bei Änderung.
     * ignore: wechselnde Zeilen (Zeitstempel, Größenangaben), die weder Version noch Diff auslösen sollen.
     */
    'backup' => [
        'at' => env('AUTOMATION_BACKUP_AT', '02:30'),        // leer = keine nächtliche Sicherung
        'timeout' => (int) env('AUTOMATION_BACKUP_TIMEOUT', 120), // Sekunden für die Ausgabe der Konfiguration
        'max_bytes' => 5 * 1024 * 1024,
        'families' => [
            'huawei' => [
                'command' => 'display current-configuration',
                'ignore' => ['^!Software Version', '^!Last configuration was (updated|saved)', '^!Time:', '^\\s*-+\\s*More\\s*-+'],
            ],
            'cisco' => [
                'command' => 'show running-config',
                'ignore' => ['^Building configuration', '^Current configuration\\s*:', '^!\\s*(Last configuration change|NVRAM config last updated|No configuration change since)',
                    '^ntp clock-period', '^\\s*--More--'],
            ],
        ],
    ],

    'profiles' => [
        'huawei_core_commit' => [
            'label' => 'Huawei mit Commit (CE, Core)',
            'family' => 'huawei',
            'pre' => ['screen-length 0 temporary'],
            'enter' => ['system-view'],
            'commit' => ['commit'],
            'discard' => ['return'],                           // Rückfrage nach nicht übernommenen Änderungen wird mit N beantwortet
            'exit' => ['return'],
            'save' => ['save'],
            'confirm' => $huaweiConfirm,
            'vlan_list' => 'huawei',
        ],
        'huawei_access_no_commit' => [
            'label' => 'Huawei ohne Commit (S-Serie, Access)',
            'family' => 'huawei',
            'pre' => ['screen-length 0 temporary'],
            'enter' => ['system-view'],
            'commit' => [],
            'discard' => [],
            'exit' => ['return'],
            'save' => ['save'],
            'confirm' => $huaweiConfirm,
            'vlan_list' => 'huawei',
        ],
        'cisco_ios' => [
            'label' => 'Cisco IOS / IOS-XE',
            'family' => 'cisco',
            'pre' => ['terminal length 0'],
            'enter' => ['configure terminal'],
            'commit' => [],
            'discard' => [],
            'exit' => ['end'],
            'save' => ['write memory'],
            'confirm' => [['\[confirm\]\s*$', ''], ['\[[^\]]*\]\?\s*$', '']],
            'vlan_list' => 'cisco',
        ],
    ],

    'templates' => [
        'set_port_description' => [
            'label' => 'Port-Beschreibung setzen',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'description' => ['label' => 'Beschreibung', 'type' => 'text', 'required' => true, 'default' => 'convention'],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'description {{description}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'description {{description}}', 'exit'],
            ],
        ],
        'set_port_vlan' => [
            'label' => 'Access-VLAN setzen (mit Schutzfunktionen)',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'vlan_id' => ['label' => 'VLAN', 'type' => 'vlan', 'required' => true],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'undo shutdown', 'port link-type access', 'port default vlan {{vlan_id}}',
                    'loopback-detect enable', 'loopback-detect action error-down', 'loopback-detect vlan {{vlan_id}}', 'dhcp snooping enable', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport mode access', 'switchport access vlan {{vlan_id}}', 'spanning-tree portfast', 'no shutdown', 'exit'],
            ],
            'rollback' => [
                'huawei' => ['interface {{interface}}', 'port default vlan {{prev_vlan_id}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport access vlan {{prev_vlan_id}}', 'exit'],
            ],
            'rollback_requires' => ['prev_vlan_id'],
        ],
        'set_port_pvid' => [
            'label' => 'Access-VLAN setzen',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'vlan_id' => ['label' => 'VLAN', 'type' => 'vlan', 'required' => true],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'port link-type access', 'port default vlan {{vlan_id}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport mode access', 'switchport access vlan {{vlan_id}}', 'exit'],
            ],
            'rollback' => [
                'huawei' => ['interface {{interface}}', 'port default vlan {{prev_vlan_id}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport access vlan {{prev_vlan_id}}', 'exit'],
            ],
            'rollback_requires' => ['prev_vlan_id'],
        ],
        'set_trunk_allowed_vlans' => [
            'label' => 'Trunk: erlaubte VLANs ersetzen',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'allowed_vlans' => ['label' => 'Erlaubte VLANs', 'type' => 'vlan_list', 'required' => true],
                'pvid' => ['label' => 'Native VLAN (PVID)', 'type' => 'vlan', 'required' => false],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'port link-type trunk', 'undo port trunk allow-pass vlan all',
                    'port trunk allow-pass vlan {{allowed_vlans}}', 'port trunk pvid vlan {{pvid}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport mode trunk', 'switchport trunk allowed vlan {{allowed_vlans}}',
                    'switchport trunk native vlan {{pvid}}', 'exit'],
            ],
        ],
        'shutdown_port' => [
            'label' => 'Port abschalten',
            'variables' => ['interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true]],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'shutdown', 'quit'],
                'cisco' => ['interface {{interface}}', 'shutdown', 'exit'],
            ],
            'rollback' => [
                'huawei' => ['interface {{interface}}', 'undo shutdown', 'quit'],
                'cisco' => ['interface {{interface}}', 'no shutdown', 'exit'],
            ],
            'rollback_requires' => ['prev_admin_up'],
        ],
        'no_shutdown_port' => [
            'label' => 'Port einschalten',
            'variables' => ['interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true]],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'undo shutdown', 'quit'],
                'cisco' => ['interface {{interface}}', 'no shutdown', 'exit'],
            ],
            'rollback' => [
                'huawei' => ['interface {{interface}}', 'shutdown', 'quit'],
                'cisco' => ['interface {{interface}}', 'shutdown', 'exit'],
            ],
            'rollback_requires' => ['prev_admin_down'],
        ],
        // PoE-Neustart (#14): Strom am Port aus, warten, wieder an. „@pause N“ und „@commit“ sind Anweisungen an den
        // Sensor (werden nicht ans Gerät gesendet); @commit übernimmt bei Commit-Profilen den ersten Schritt, sonst
        // höben sich Aus und Ein in einer Kandidatenkonfiguration auf.
        'poe_cycle' => [
            'label' => 'PoE aus- und wieder einschalten',
            'requires' => 'poe',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'off_seconds' => ['label' => 'Aus für (Sekunden)', 'type' => 'seconds', 'required' => false, 'default' => '5'],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'undo poe enable', 'quit', '@commit', '@pause {{off_seconds}}', 'interface {{interface}}', 'poe enable', 'quit'],
                'cisco' => ['interface {{interface}}', 'power inline never', 'exit', '@pause {{off_seconds}}', 'interface {{interface}}', 'power inline auto', 'exit'],
            ],
            // Rückbau = PoE wieder an (falls der zweite Schritt scheitert)
            'rollback' => [
                'huawei' => ['interface {{interface}}', 'poe enable', 'quit'],
                'cisco' => ['interface {{interface}}', 'power inline auto', 'exit'],
            ],
        ],
        // Vorlagen ohne Port (scope device): wirken auf das ganze Gerät, z. B. für Rollouts über mehrere Switches (#21)
        'create_vlan' => [
            'label' => 'VLAN anlegen',
            'scope' => 'device',
            'variables' => [
                'vlan_id' => ['label' => 'VLAN', 'type' => 'vlan', 'required' => true],
                'name' => ['label' => 'Name', 'type' => 'vlan_name', 'required' => false],
            ],
            // Kein Rückbau: das VLAN kann vorher schon bestanden haben, Löschen würde es dann entfernen
            'commands' => [
                'huawei' => ['vlan {{vlan_id}}', 'name {{name}}', 'quit'],
                'cisco' => ['vlan {{vlan_id}}', 'name {{name}}', 'exit'],
            ],
        ],
        'add_trunk_vlans' => [
            'label' => 'Trunk: VLANs zusätzlich erlauben',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'vlans' => ['label' => 'VLANs', 'type' => 'vlan_list', 'required' => true],
            ],
            // Kein Rückbau: ein VLAN kann vorher schon erlaubt gewesen sein
            'commands' => [
                'huawei' => ['interface {{interface}}', 'port trunk allow-pass vlan {{vlans}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport trunk allowed vlan add {{vlans}}', 'exit'],
            ],
        ],
        'remove_trunk_vlans' => [
            'label' => 'Trunk: VLANs entfernen',
            'variables' => [
                'interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true],
                'vlans' => ['label' => 'VLANs', 'type' => 'vlan_list', 'required' => true],
            ],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'undo port trunk allow-pass vlan {{vlans}}', 'quit'],
                'cisco' => ['interface {{interface}}', 'switchport trunk allowed vlan remove {{vlans}}', 'exit'],
            ],
        ],
        'cleanup_port' => [
            'label' => 'Port freigeben (abschalten, Konfiguration entfernen)',
            'variables' => ['interface' => ['label' => 'Interface', 'type' => 'interface', 'required' => true]],
            'commands' => [
                'huawei' => ['interface {{interface}}', 'shutdown', 'undo port link-type', 'undo port default vlan', 'undo dhcp snooping enable',
                    'undo description', 'undo loopback-detect enable', 'quit'],
                'cisco' => ['interface {{interface}}', 'shutdown', 'no switchport access vlan', 'no description', 'exit'],
            ],
        ],
    ],
];
