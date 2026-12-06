<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Netzwerkdomäne (aus DEV übernommen, bereinigt, siehe docs/analyse/03 § 2):
 * - Kundenbindung über customer_id an jeder Wurzel-Entität (B-20)
 * - Metadaten direkt an der Entität statt 1:1-Tabelle „metadata“
 * - device_port_ip in den Port gezogen (war praktisch 1:1)
 * - Soll/Ist: expected_* bzw. is_expected; Scans/Abgleiche schreiben nur Ist
 * - Fremdschlüssel mit Indizes
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->string('default_cable_type', 50)->nullable()->after('notes');
        });

        Schema::create('locations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->constrained()->cascadeOnDelete();
            $t->uuid('parent_id')->nullable();
            $t->string('type', 20); // building, floor, room, rack
            $t->string('name');
            $t->string('status', 20)->default('active');
            $t->text('description')->nullable();
            $t->unsignedSmallInteger('rack_units')->nullable();      // Höhe in HE (Rack)
            $t->decimal('max_load_kg', 8, 2)->nullable();             // Traglast (Rack, #25)
            $t->decimal('floor_area_m2', 8, 2)->nullable();           // Raumfläche (#47)
            $t->timestamps();
            $t->index(['customer_id', 'type']);
            $t->index(['site_id', 'parent_id']);
        });
        // Selbstbezug erst nach dem Primärschlüssel (PostgreSQL legt ihn beim Erstellen zuletzt an)
        Schema::table('locations', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('locations')->nullOnDelete();
        });

        Schema::create('devices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUuid('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $t->foreignUuid('expected_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $t->string('name');
            $t->string('type', 30);
            $t->string('status', 20)->default('active');
            $t->string('manufacturer')->nullable();
            $t->string('model')->nullable();
            $t->string('serial')->nullable();
            $t->string('asset_tag')->nullable();
            $t->string('mac_address', 17)->nullable();                // Basis-/Chassis-MAC
            $t->string('mgmt_ip', 45)->nullable();
            $t->string('firmware')->nullable();
            $t->unsignedSmallInteger('rack_position')->nullable();    // unterste HE
            $t->unsignedSmallInteger('rack_units')->nullable();       // belegte HE
            $t->decimal('weight_kg', 8, 2)->nullable();
            $t->string('stack_group')->nullable();                    // DEV: item_group
            $t->unsignedSmallInteger('stack_unit')->nullable();
            $t->text('description')->nullable();
            $t->string('source', 20)->default('manual');               // manual, cli, unifi, snmp, import
            $t->string('external_id')->nullable();                     // z. B. UniFi-Geräte-ID
            $t->unsignedBigInteger('cybertools_device_id')->nullable();
            $t->timestamp('last_observed_at')->nullable();             // letzter erfolgreicher Abgleich dieses Geräts
            $t->timestamps();
            $t->index(['customer_id', 'type']);
            $t->index(['customer_id', 'name']);
            $t->index('location_id');
            $t->index('mac_address');
            $t->index('serial');
            $t->index('stack_group');
            $t->index(['customer_id', 'source', 'external_id']);
        });

        Schema::create('device_ports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->unsignedInteger('sort')->default(0);
            $t->string('type', 20)->default('rj45');
            $t->string('status', 20)->default('active');
            $t->boolean('coupling')->default(false);                   // Durchreiche auf Portebene
            $t->boolean('poe')->default(false);
            $t->text('description')->nullable();
            // Ist (nur Abgleich/Scan schreibt) und Soll (nur bewusste Aktion)
            $t->string('mac_address', 17)->nullable();
            $t->unsignedInteger('speed')->nullable();                  // Mbit/s
            $t->unsignedInteger('expected_speed')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('expected_ip', 45)->nullable();
            $t->string('hostname')->nullable();
            $t->string('expected_hostname')->nullable();
            $t->boolean('dhcp')->nullable();
            $t->boolean('expected_dhcp')->nullable();
            $t->string('observed_name')->nullable();                   // ifName bzw. Name im Controller
            $t->string('oper_status', 10)->nullable();                 // up, down
            $t->string('admin_status', 10)->nullable();                // up, down
            $t->decimal('poe_power_w', 6, 2)->nullable();
            $t->date('last_active_on')->nullable();
            $t->timestamp('observed_at')->nullable();
            $t->string('external_id')->nullable();                     // z. B. UniFi-Portindex
            $t->timestamps();
            $t->index(['device_id', 'sort']);
            $t->index('name');
            $t->index('mac_address');
            $t->index('ip');
        });

        Schema::create('device_port_vlans', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('device_port_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('vlan');
            $t->boolean('tagged')->default(false);
            $t->boolean('is_expected')->default(false);
            $t->timestamps();
            $t->unique(['device_port_id', 'vlan', 'is_expected']);
        });

        Schema::create('connections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('port_a_id')->nullable()->constrained('device_ports')->nullOnDelete();
            $t->foreignUuid('port_b_id')->nullable()->constrained('device_ports')->nullOnDelete();
            $t->foreignUuid('expected_port_a_id')->nullable()->constrained('device_ports')->nullOnDelete();
            $t->foreignUuid('expected_port_b_id')->nullable()->constrained('device_ports')->nullOnDelete();
            $t->string('cable_name')->nullable();
            $t->string('cable_type', 50)->nullable();
            $t->decimal('length_m', 8, 2)->nullable();
            $t->boolean('crossover')->default(false);
            $t->unsignedInteger('speed')->nullable();
            $t->string('group')->nullable();
            $t->string('status', 20)->default('active');
            $t->string('source', 20)->default('manual');
            $t->text('description')->nullable();
            $t->timestamps();
            $t->index('port_a_id');
            $t->index('port_b_id');
            $t->index('expected_port_a_id');
            $t->index('expected_port_b_id');
        });

        Schema::create('vlans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedSmallInteger('vid');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('color', 7)->nullable();                          // #26 Einfärben
            $t->string('source', 20)->default('manual');
            $t->string('external_id')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'vid']);
        });

        Schema::create('ip_ranges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUuid('vlan_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name')->nullable();
            $t->string('cidr', 49);
            $t->string('gateway', 45)->nullable();
            $t->string('dns_servers')->nullable();
            $t->string('dns_zone')->nullable();
            $t->string('dhcp_server', 45)->nullable();
            $t->string('dhcp_start', 45)->nullable();
            $t->string('dhcp_end', 45)->nullable();
            $t->string('source', 20)->default('manual');
            $t->string('external_id')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'cidr']);
        });

        Schema::create('device_port_neighbors', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('device_port_id')->constrained()->cascadeOnDelete();
            $t->string('remote_sys_name')->nullable();
            $t->string('remote_chassis_id')->nullable();
            $t->string('remote_port_id')->nullable();
            $t->string('remote_port_desc')->nullable();
            $t->string('remote_mgmt_ip', 45)->nullable();
            $t->string('source', 20)->default('lldp');
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->unique(['device_port_id', 'remote_chassis_id', 'remote_port_id'], 'port_neighbor_unique');
        });

        Schema::create('device_port_nodes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('device_port_id')->constrained()->cascadeOnDelete();
            $t->string('mac_address', 17);
            $t->string('ip', 45)->nullable();
            $t->string('hostname')->nullable();
            $t->unsignedSmallInteger('vlan')->nullable();
            $t->string('source', 20)->default('fdb');
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->unique(['device_port_id', 'mac_address']);
            $t->index('mac_address');
        });

        Schema::create('device_lifecycle_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $t->string('event', 30); // purchased, installed, warranty_end, end_of_sale, end_of_support, replaced, retired, other
            $t->date('date');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['device_id', 'date']);
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->string('subject_type', 50);
            $t->string('subject_id', 36);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source', 20);   // ui, api, cli, unifi, snmp, system
            $t->string('action', 50);
            $t->text('message');
            $t->json('data')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['subject_type', 'subject_id']);
            $t->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['journal_entries', 'device_lifecycle_events', 'device_port_nodes', 'device_port_neighbors', 'ip_ranges', 'vlans',
            'connections', 'device_port_vlans', 'device_ports', 'devices', 'locations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('default_cable_type'));
    }
};
