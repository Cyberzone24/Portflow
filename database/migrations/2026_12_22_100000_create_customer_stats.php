<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tageswerte je Kunde für den Verlauf im Statistik-Dashboard (#20) */
    public function up(): void
    {
        Schema::create('customer_stats', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->json('metrics');
            $t->timestamps();
            $t->unique(['customer_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_stats');
    }
};
