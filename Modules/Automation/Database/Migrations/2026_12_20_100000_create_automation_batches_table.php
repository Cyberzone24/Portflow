<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rollout über mehrere Geräte (#21): Schritte aus Vorlagen, Gerät für Gerät ausgeführt
        Schema::create('automation_batches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->string('name', 150);
            $t->json('steps');                                // je Schritt: Vorlage, Variablen, Ziele
            $t->string('strategy', 10)->nullable();           // Fehlerstrategie je Sitzung; null = je Zugang
            $t->boolean('stop_on_error')->default(true);      // nach einem Gerät mit Fehler anhalten
            $t->string('status', 16)->default('pending');     // pending, running, stopped, done, partial, cancelled
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'status']);
        });

        Schema::table('automation_changes', function (Blueprint $t) {
            $t->foreignUuid('batch_id')->nullable()->after('customer_id')->constrained('automation_batches')->cascadeOnDelete();
            $t->unsignedInteger('batch_position')->nullable()->after('batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('automation_changes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('batch_id');
            $t->dropColumn('batch_position');
        });
        Schema::dropIfExists('automation_batches');
    }
};
