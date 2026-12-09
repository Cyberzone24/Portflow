<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gerätevorlagen (kundenübergreifend): Typ, Hersteller, Modell, Maße und Ports
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_templates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name')->unique();
            $t->string('type', 30);
            $t->string('manufacturer')->nullable();
            $t->string('model')->nullable();
            $t->unsignedSmallInteger('rack_units')->nullable();
            $t->decimal('weight_kg', 8, 2)->nullable();
            $t->json('ports');                       // [{name, type, poe}]
            $t->text('description')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_templates');
    }
};
