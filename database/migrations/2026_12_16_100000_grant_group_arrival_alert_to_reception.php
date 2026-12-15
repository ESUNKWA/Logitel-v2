<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Group bookings, step 3 (client request, 2026-12-16): the silent alert « salariés pas encore
 * arrivés » is for the Réception and the Gérant (who holds every permission through the system
 * role). Grants `alerts.group_arrivals` to the Réception role.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('slug', 'reception')->value('id');
        if ($roleId && ! DB::table('permission_role')->where('role_id', $roleId)->where('permission', 'alerts.group_arrivals')->exists()) {
            DB::table('permission_role')->insert(['role_id' => $roleId, 'permission' => 'alerts.group_arrivals']);
        }
    }

    public function down(): void
    {
        DB::table('permission_role')->where('permission', 'alerts.group_arrivals')->delete();
    }
};
