<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Laravel-Datenbankkanal: Benachrichtigungen in der Oberfläche
        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->json('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('level', 10)->default('minimal');      // off, minimal, progress, all
            $t->boolean('mail')->default(true);
            $t->boolean('telegram')->default(false);
            $t->string('telegram_chat_id', 32)->nullable();
            $t->boolean('daily_summary')->default(true);
            $t->json('customer_ids')->nullable();              // null = alle sichtbaren Kunden
            $t->timestamps();
        });

        // Zustand der Überwachung: Cursor, letzter Status je Objekt, Entprellung
        Schema::create('notification_states', function (Blueprint $t) {
            $t->string('key', 191)->primary();
            $t->json('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_states');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
    }
};
