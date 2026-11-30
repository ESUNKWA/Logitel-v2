<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * « Prestataire » (client request, 2026-11-30): the software provider's system role — every right
 * of the Gérant, plus the hotel's modules (website, services, orders). Never editable, never
 * given from the application: accounts come from the server (php artisan hotel:create-provider).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('roles')->where('slug', 'prestataire')->exists()) {
            return;
        }

        // A role already named « Prestataire » by the hotel keeps its name.
        $name = DB::table('roles')->where('name', 'Prestataire')->exists() ? 'Prestataire (éditeur du logiciel)' : 'Prestataire';

        DB::table('roles')->insert([
            'name' => $name,
            'slug' => 'prestataire',
            'description' => 'Éditeur du logiciel : tous les droits du gérant, et l\'activation des modules de l\'hôtel.',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Its accounts lose their role (users.role_id is nullOnDelete) and can no longer log in.
        DB::table('roles')->where('slug', 'prestataire')->delete();
    }
};
