<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\UserManagement\Support\Permissions;

// Konfigurationsprüfung: Befunde, Regel-Einstellungen je Kunde, Protokoll der Prüfläufe
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_findings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source', 20)->default('check');          // check (Regelwerk), scan (Sensor)
            $t->string('rule', 60);                               // z. B. wlan.open
            $t->unsignedSmallInteger('rule_version')->default(1);
            $t->string('fingerprint', 191);                       // eindeutig je Kunde und Regel, z. B. Geräte-ID
            $t->string('severity', 10);                           // info, low, medium, high, critical
            $t->string('title');
            $t->text('details')->nullable();
            $t->string('subject_type', 40)->nullable();           // Device, DevicePort, Wlan, IpRange, Host
            $t->string('subject_id', 64)->nullable();
            $t->string('subject_label')->nullable();
            $t->string('host', 45)->nullable();
            $t->string('service', 60)->nullable();
            $t->string('cve', 30)->nullable();
            $t->json('data')->nullable();
            $t->string('status', 10)->default('open');            // open, accepted, fixed
            $t->text('accepted_reason')->nullable();
            $t->date('accepted_until')->nullable();
            $t->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->timestamp('fixed_at')->nullable();
            $t->timestamps();
            $t->unique(['customer_id', 'rule', 'fingerprint']);
            $t->index(['customer_id', 'status', 'severity']);
        });

        Schema::create('security_rule_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->string('rule', 60);
            $t->boolean('enabled')->default(true);
            $t->json('options')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['customer_id', 'rule']);
        });

        Schema::create('security_check_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->string('trigger', 20);                            // schedule, sync, manual
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->json('stats')->nullable();
            $t->text('error')->nullable();
            $t->index(['customer_id', 'started_at']);
        });

        Permissions::seed(); // neues Recht security.manage
    }

    public function down(): void
    {
        Schema::dropIfExists('security_check_runs');
        Schema::dropIfExists('security_rule_settings');
        Schema::dropIfExists('security_findings');
    }
};
