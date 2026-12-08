<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SNMP-Zugang je Gerät (bei Stacks am Stack-Master); Zugangsdaten verschlüsselt
        Schema::create('snmp_targets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignUuid('sensor_id')->nullable()->constrained()->nullOnDelete(); // null = automatisch wählen
            $t->string('host', 45)->nullable();                                       // null = Management-IP des Geräts
            $t->unsignedInteger('port')->default(161);
            $t->string('version', 2)->default('2c');
            $t->text('community')->nullable();
            $t->string('username')->nullable();
            $t->string('auth_protocol', 10)->nullable();
            $t->text('auth_password')->nullable();
            $t->string('priv_protocol', 10)->nullable();
            $t->text('priv_password')->nullable();
            $t->json('modules')->nullable();                                          // null = alle
            $t->unsignedInteger('interval_minutes')->nullable();
            $t->boolean('enabled')->default(true);
            $t->foreignUuid('last_job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->timestamp('last_poll_at')->nullable();
            $t->string('last_status', 10)->nullable();                                // ok, partial, failed
            $t->text('last_error')->nullable();
            $t->json('last_stats')->nullable();
            $t->json('counters')->nullable();                                         // ifIndex → Oktette (Aktivität über Delta)
            $t->json('snapshot')->nullable();                                         // Interfaces und ARP der letzten Abfrage (Berichte)
            $t->timestamps();
            $t->index(['customer_id', 'enabled']);
        });

        Schema::table('device_ports', function (Blueprint $t) {
            $t->string('poe_status', 12)->nullable()->after('poe_power_w');          // Ist: delivering, searching, disabled, fault
        });
    }

    public function down(): void
    {
        Schema::table('device_ports', fn (Blueprint $t) => $t->dropColumn('poe_status'));
        Schema::dropIfExists('snmp_targets');
    }
};
