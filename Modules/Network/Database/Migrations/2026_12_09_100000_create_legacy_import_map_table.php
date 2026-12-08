<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Zuordnung alter Datensätze (DEV/main) zu neuen: Import ist wiederholbar, ein zweiter Lauf aktualisiert statt zu duplizieren
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_import_map', function (Blueprint $t) {
            $t->id();
            $t->string('source_table', 40);
            $t->uuid('source_id');
            $t->string('target_type', 40);
            $t->string('target_id', 36);
            $t->foreignUuid('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $t->json('data')->nullable();   // Rohwerte ohne Gegenstück, z. B. 3D-Position/-Größe
            $t->timestamps();
            $t->unique(['source_table', 'source_id']);
            $t->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_import_map');
    }
};
