<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Konfigurationssicherung per SSH (#53): Versionen nur bei Änderung, Inhalt verschlüsselt */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_configs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('sensor_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->longText('content');                         // verschlüsselt (enthält Passwort-Hashes, Communities)
            $t->char('hash', 64);                            // SHA-256 des Klartexts ohne wechselnde Zeilen
            $t->unsignedInteger('size');
            $t->unsignedInteger('lines');
            $t->unsignedInteger('added')->nullable();        // gegenüber der Vorversion
            $t->unsignedInteger('removed')->nullable();
            $t->timestamp('fetched_at');                     // zuerst mit diesem Stand gesehen
            $t->timestamp('last_seen_at');                   // zuletzt unverändert bestätigt
            $t->timestamps();
            $t->index(['device_id', 'fetched_at']);
        });

        Schema::table('automation_targets', function (Blueprint $t) {
            $t->boolean('backup')->default(true);           // nächtliche Sicherung
            $t->foreignUuid('backup_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->timestamp('backup_at')->nullable();
            $t->string('backup_status', 10)->nullable();     // ok, failed
            $t->text('backup_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automation_targets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('backup_job_id');
            $t->dropColumn(['backup', 'backup_at', 'backup_status', 'backup_error']);
        });
        Schema::dropIfExists('device_configs');
    }
};
