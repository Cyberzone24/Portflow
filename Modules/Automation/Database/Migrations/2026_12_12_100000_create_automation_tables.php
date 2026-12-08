<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\UserManagement\Support\Permissions;

return new class extends Migration
{
    public function up(): void
    {
        // SSH-Zugang je Gerät (bei Stacks am Stack-Master); Zugangsdaten verschlüsselt, Host-Key beim ersten Kontakt gemerkt
        Schema::create('automation_targets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignUuid('sensor_id')->nullable()->constrained()->nullOnDelete();   // null = automatisch wählen
            $t->string('host', 45)->nullable();                                         // null = Management-IP des Geräts
            $t->unsignedInteger('port')->default(22);
            $t->string('profile', 50);
            $t->string('username', 100);
            $t->text('password')->nullable();
            $t->text('private_key')->nullable();
            $t->text('passphrase')->nullable();
            $t->string('host_key', 100)->nullable();                                    // SHA256-Fingerprint
            $t->string('strategy', 10)->nullable();                                     // null = Standard aus der Konfiguration
            $t->boolean('save')->default(true);
            $t->foreignUuid('last_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->timestamp('last_run_at')->nullable();
            $t->string('last_status', 10)->nullable();                                  // ok, partial, failed
            $t->text('last_error')->nullable();
            $t->timestamps();
        });

        // Geplante bzw. ausgeführte Änderungen (Warteschlange je Gerät)
        Schema::create('automation_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_port_id')->nullable()->constrained()->nullOnDelete();
            $t->string('template', 50);
            $t->string('profile', 50);
            $t->json('variables');
            $t->json('commands');
            $t->json('rollback')->nullable();
            $t->string('status', 16)->default('pending');   // pending, queued, done, failed, skipped, discarded, rolled_back, rollback_failed, cancelled
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignUuid('sensor_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->json('result')->nullable();                 // je Befehl: Status und Ausgabe
            $t->text('error')->nullable();
            $t->timestamp('executed_at')->nullable();
            $t->timestamps();
            $t->index(['device_id', 'status']);
            $t->index(['customer_id', 'status']);
        });

        Permissions::seed(); // neues Recht automation.execute
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_changes');
        Schema::dropIfExists('automation_targets');
    }
};
