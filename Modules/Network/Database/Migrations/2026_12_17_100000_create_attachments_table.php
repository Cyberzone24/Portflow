<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Anhänge (Fotos, Dokumente) an Geräten oder Orten; die Datei selbst liegt auf dem Laufwerk „disk“
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('device_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignUuid('location_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('disk', 40);
            $t->string('path');
            $t->string('name');                      // Originalname
            $t->string('mime', 120);
            $t->unsignedBigInteger('size');
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->string('description', 500)->nullable();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['device_id', 'created_at']);
            $t->index(['location_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
