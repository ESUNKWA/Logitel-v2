<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * « Tarif négocié » (client request, 2026-12-05): a fifth formula where the réception agrees the
 * price and the departure time with the guest, with an optional reason. Existing files are not
 * touched (no value for the new column). The new permission is given to the Réception, like the
 * other desk work; the Gérant can take it back in Configuration → Rôles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('negotiated_reason')->nullable()->after('discount_at');
        });

        $reception = DB::table('roles')->where('slug', 'reception')->value('id');
        if ($reception && ! DB::table('permission_role')->where(['role_id' => $reception, 'permission' => 'affectations.negotiate'])->exists()) {
            DB::table('permission_role')->insert(['role_id' => $reception, 'permission' => 'affectations.negotiate']);
        }
    }

    public function down(): void
    {
        DB::table('permission_role')->where('permission', 'affectations.negotiate')->delete();

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('negotiated_reason');
        });
    }
};
