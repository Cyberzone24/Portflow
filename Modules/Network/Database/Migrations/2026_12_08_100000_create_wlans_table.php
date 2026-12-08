<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// WLANs (SSIDs) je Kunde bzw. Standort: Selbstdokumentation aus UniFi und Grundlage der WLAN-Prüfregeln
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wlans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUuid('vlan_id')->nullable()->constrained()->nullOnDelete();
            $t->string('ssid');
            $t->string('security', 20)->default('wpa_personal');   // open, wep, wpa_personal, wpa_enterprise
            $t->string('protocol', 20)->nullable();                  // wpa1, wpa2, wpa3, wpa2_wpa3
            $t->string('encryption', 20)->nullable();                // ccmp, tkip, auto
            $t->boolean('is_guest')->default(false);
            $t->boolean('client_isolation')->nullable();
            $t->boolean('hidden')->default(false);
            $t->boolean('enabled')->default(true);
            $t->string('band', 20)->nullable();
            $t->text('description')->nullable();
            $t->string('source', 20)->default('manual');
            $t->string('external_id')->nullable();
            $t->timestamp('observed_at')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'ssid']);
            $t->index(['customer_id', 'source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wlans');
    }
};
