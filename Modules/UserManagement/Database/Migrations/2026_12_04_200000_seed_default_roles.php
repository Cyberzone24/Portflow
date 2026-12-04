<?php

use Illuminate\Database\Migrations\Migration;
use Modules\UserManagement\Support\Permissions;

// Rollen und Rechte gehören zum Schema: so reicht „migrate“ für eine lauffähige Installation
return new class extends Migration
{
    public function up(): void
    {
        Permissions::seed();
    }

    public function down(): void
    {
        // Rollen bleiben bestehen (könnten Benutzern zugeordnet sein)
    }
};
