<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Objekte mit eigenen Feldern (#59) */
    private const TABLES = ['devices', 'locations', 'device_ports', 'connections'];

    public function up(): void
    {
        Schema::create('custom_fields', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->nullable()->constrained()->cascadeOnDelete(); // null = für alle Kunden
            $t->string('entity', 20);                 // device, location, port, connection
            $t->string('key', 50);                    // Schlüssel in der JSON-Spalte, unveränderlich
            $t->string('label', 100);
            $t->string('type', 10);                   // text, number, date, select, url, bool
            $t->json('options')->nullable();          // Auswahlwerte
            $t->boolean('required')->default(false);
            $t->boolean('show_in_list')->default(false);
            $t->unsignedInteger('sort')->default(0);
            $t->string('description', 500)->nullable();
            $t->timestamps();
            $t->index(['entity', 'customer_id']);
        });

        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->json('custom')->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('custom'));
        }
        Schema::dropIfExists('custom_fields');
    }
};
