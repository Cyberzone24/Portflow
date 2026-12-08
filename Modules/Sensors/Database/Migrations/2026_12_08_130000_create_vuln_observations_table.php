<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stand des letzten Schwachstellen-Scans je Host: erkannte Softwareversionen (CPE, CVEs löst der Master über die NVD auf)
 * und Treffer von Nuclei. Ein neuer Scan ersetzt die Einträge der gescannten Adressen; Discovery-Scans ändern nichts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vuln_observations', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUuid('job_id')->nullable()->constrained('sensor_jobs')->nullOnDelete();
            $t->string('ip', 45);
            $t->unsignedInteger('port')->nullable();
            $t->string('proto', 3)->default('tcp');
            $t->string('kind', 10);                 // cpe | nuclei
            $t->string('cpe')->nullable();          // nmap-CPE (2.2-URI), z. B. cpe:/a:openbsd:openssh:7.4p1
            $t->string('product', 80)->nullable();
            $t->string('version', 80)->nullable();
            $t->string('template', 200)->nullable(); // Nuclei-Template-ID
            $t->string('name')->nullable();
            $t->string('severity', 10)->nullable();
            $t->json('cves')->nullable();
            $t->string('matched_at', 500)->nullable();
            $t->json('data')->nullable();
            $t->timestamp('observed_at');
            $t->index(['customer_id', 'kind']);
            $t->index('cpe');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vuln_observations');
    }
};
