<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kunde = Mandant. Mit Cybertools-Anbindung ist Cybertools führend (source = cybertools).
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('customer_number')->nullable()->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('street')->nullable();
            $table->string('address_addition')->nullable();
            $table->string('zip_code', 20)->nullable();
            $table->string('city')->nullable();
            $table->string('country', 2)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('source', 20)->default('local');
            $table->unsignedBigInteger('cybertools_id')->nullable()->unique();
            $table->string('cybertools_url')->nullable();
            // Leistungsmerkmale aller aktiven Verträge (aus Cybertools), z. B. ["monitoring","network_scan"]
            $table->json('features')->nullable();
            $table->timestamp('cybertools_synced_at')->nullable();
            $table->timestamp('documentation_link_pushed_at')->nullable();
            // Archiviert statt gelöscht: Doku bleibt erhalten, Abgleiche und Scans stoppen
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
            $table->index('name');
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('street')->nullable();
            $table->string('address_addition')->nullable();
            $table->string('zip_code', 20)->nullable();
            $table->string('city')->nullable();
            $table->string('country', 2)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->boolean('is_primary')->default(false);
            // customer_address = aus der Kundenanschrift übernommen und mit ihr abgeglichen; manual = in Portflow gepflegt
            $table->string('source', 20)->default('manual');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'name']);
        });

        // Kundenzuordnung für Benutzer ohne „customers.view-all“
        Schema::create('customer_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['user_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_user');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('customers');
    }
};
