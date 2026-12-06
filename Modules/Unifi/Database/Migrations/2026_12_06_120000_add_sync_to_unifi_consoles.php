<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unifi_consoles', function (Blueprint $t) {
            // UniFi-Site dieser Konsole (ID, interne Referenz wie „default“ oder Name); leer = einzige bzw. Standard-Site
            $t->string('unifi_site')->nullable()->after('network_path');
            $t->boolean('sync_enabled')->default(true)->after('verify_tls');
            $t->timestamp('last_sync_at')->nullable();
            $t->string('last_sync_status', 10)->nullable(); // ok, partial, failed
            $t->text('last_sync_error')->nullable();
            $t->json('last_sync_stats')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('unifi_consoles', function (Blueprint $t) {
            $t->dropColumn(['unifi_site', 'sync_enabled', 'last_sync_at', 'last_sync_status', 'last_sync_error', 'last_sync_stats']);
        });
    }
};
