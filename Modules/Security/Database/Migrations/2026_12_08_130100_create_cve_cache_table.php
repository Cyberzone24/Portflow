<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CVE-Treffer je Softwareversion (CPE 2.3) aus der NVD, kundenübergreifend zwischengespeichert
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cve_cache', function (Blueprint $t) {
            $t->string('cpe', 255)->primary();
            $t->boolean('ok')->default(false);
            $t->unsignedInteger('total')->default(0);
            $t->json('cves')->nullable();          // [{id, score, severity, kev, published, summary}] passend zur Version
            $t->string('error', 500)->nullable();
            $t->timestamp('fetched_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cve_cache');
    }
};
