<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stand je abgeglichener Ressource; cursor = meta.server_time des letzten erfolgreichen Laufs (Uhr von Cybertools)
        Schema::create('integration_sync_states', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('cursor')->nullable();
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('stats')->nullable();
            $table->timestamps();
        });

        // Spiegel der Wartungsverträge (für Leistungsmerkmale je Kunde)
        Schema::create('cybertools_contracts', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary(); // ID in Cybertools
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('cybertools_customer_id')->nullable()->index();
            $table->string('contract_number')->nullable();
            $table->string('name')->nullable();
            $table->string('kind')->nullable();
            $table->string('status', 20);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->json('features')->nullable();
            $table->json('sla')->nullable();
            $table->string('url')->nullable();
            $table->timestamp('remote_updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        // Spiegel des Inventars (Abgleich mit Netzwerkgeräten über MAC bzw. Seriennummer)
        Schema::create('cybertools_devices', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary(); // ID in Cybertools
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('cybertools_customer_id')->nullable()->index();
            $table->string('status')->nullable();
            $table->string('category')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable()->index();
            $table->string('asset_tag')->nullable();
            $table->json('mac_addresses')->nullable();
            $table->date('purchase_date')->nullable();
            $table->date('deploy_date')->nullable();
            $table->date('manufacturer_warranty_until')->nullable();
            $table->date('warranty_until')->nullable();
            $table->string('url')->nullable();
            $table->timestamp('remote_updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        // MAC → Inventargerät (indiziert, für schnelle Zuordnung von UniFi-/SNMP-Daten)
        Schema::create('cybertools_device_macs', function (Blueprint $table) {
            $table->unsignedBigInteger('cybertools_device_id');
            $table->string('mac', 17)->index();
            $table->primary(['cybertools_device_id', 'mac']);
            $table->foreign('cybertools_device_id')->references('id')->on('cybertools_devices')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cybertools_device_macs');
        Schema::dropIfExists('cybertools_devices');
        Schema::dropIfExists('cybertools_contracts');
        Schema::dropIfExists('integration_sync_states');
    }
};
