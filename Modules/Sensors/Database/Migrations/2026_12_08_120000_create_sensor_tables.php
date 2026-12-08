<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sensoren, Job-Warteschlange, Scan-Richtlinien je Standort und Discovery-Ergebnisse
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sensors', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->nullable()->constrained()->cascadeOnDelete(); // null = lokaler Sensor des Masters
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->string('token_hash', 64)->nullable()->unique();
            $t->string('token_hint', 8)->nullable();
            $t->string('enrollment_hash', 64)->nullable()->unique();
            $t->timestamp('enrollment_expires_at')->nullable();
            $t->timestamp('enrolled_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->string('last_ip', 45)->nullable();
            $t->string('version', 40)->nullable();
            $t->string('hostname')->nullable();
            $t->string('platform')->nullable();
            $t->json('capabilities')->nullable();
            $t->timestamps();
            $t->index('customer_id');
        });

        Schema::create('scan_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->cascadeOnDelete(); // null = gilt für alle Standorte des Kunden
            $t->json('exclusions')->nullable();          // IPs/Netze, die nie gescannt werden (Medizintechnik, SPS …)
            $t->time('window_start')->nullable();         // Scan-Fenster (Ortszeit der Instanz)
            $t->time('window_end')->nullable();
            $t->unsignedInteger('max_rate')->nullable();  // Pakete/s
            $t->unsignedSmallInteger('top_ports')->nullable();
            $t->timestamps();
            $t->unique(['customer_id', 'site_id']);
        });

        Schema::create('sensor_jobs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUuid('sensor_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 30);                       // discovery
            $t->string('status', 20)->default('queued');   // queued, running, done, failed, cancelled, expired
            $t->json('params');
            $t->json('result')->nullable();               // Zusammenfassung
            $t->text('error')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('not_before')->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['sensor_id', 'status']);
            $t->index(['customer_id', 'created_at']);
        });

        Schema::create('scan_hosts', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('ip', 45);
            $t->string('mac_address', 17)->nullable();
            $t->string('vendor')->nullable();
            $t->string('hostname')->nullable();
            $t->string('os')->nullable();
            $t->json('services')->nullable();             // [{port, proto, service, product, version}]
            $t->foreignUuid('device_id')->nullable()->constrained()->nullOnDelete(); // dokumentiertes Gerät, falls zugeordnet
            $t->foreignUuid('last_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->unique(['customer_id', 'ip']);
            $t->index('mac_address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_hosts');
        Schema::dropIfExists('sensor_jobs');
        Schema::dropIfExists('scan_policies');
        Schema::dropIfExists('sensors');
    }
};
