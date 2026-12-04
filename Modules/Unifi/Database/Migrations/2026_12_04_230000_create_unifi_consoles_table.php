<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // UniFi-Konsole (UDM, Cloud Key, selbst gehosteter Controller) eines Kunden
        Schema::create('unifi_consoles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            // local = direkt (https://<konsole>), cloud = über api.ui.com/v1/connector/consoles/{console_id}
            $table->string('mode', 10);
            $table->string('base_url')->nullable();
            $table->string('console_id')->nullable();
            // Pfad der Network-Anwendung: Standard /proxy/network (UniFi OS); selbst gehostet meist leer
            $table->string('network_path')->nullable();
            $table->text('api_key'); // verschlüsselt (encrypted-Cast)
            $table->boolean('verify_tls')->default(true);
            $table->timestamp('last_probe_at')->nullable();
            $table->json('last_probe_summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unifi_consoles');
    }
};
