<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 3D-Ansicht (#74): Lage und Maße von Räumen und Racks (cm, Drehung in Grad um die Hochachse),
 * Leistungsaufnahme und Phase von Geräten (USV/PDU-Phasen, Last je Phase).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $t) {
            $t->unsignedInteger('width_cm')->nullable();    // Rack: Breite, Raum: Ausdehnung in x
            $t->unsignedInteger('depth_cm')->nullable();    // Rack: Tiefe, Raum: Ausdehnung in y
            $t->integer('pos_x_cm')->nullable();            // Rack im Raum: linke vordere Ecke
            $t->integer('pos_y_cm')->nullable();
            $t->unsignedSmallInteger('rotation')->nullable(); // 0, 90, 180, 270 …
        });
        Schema::table('devices', function (Blueprint $t) {
            $t->unsignedInteger('power_w')->nullable();     // typische Leistungsaufnahme
            $t->string('phase', 3)->nullable();             // L1, L2, L3 oder 3P (USV/PDU, sonst über das Stromkabel)
        });
    }

    public function down(): void
    {
        Schema::table('locations', fn (Blueprint $t) => $t->dropColumn(['width_cm', 'depth_cm', 'pos_x_cm', 'pos_y_cm', 'rotation']));
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn(['power_w', 'phase']));
    }
};
