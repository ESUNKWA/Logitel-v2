<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customers' orders at the restaurant and the bar (client request, 2026-11-28): a waitress opens a
 * « note » for a table or a customer (free name), adds orders to it (food and drinks), marks each
 * served, cashes it before or after, and closes it once served and settled.
 *  - order_tabs: the note (label, open / closed, optionally charged to a stay in progress);
 *  - tab_orders: each round ordered (to serve → served, or cancelled);
 *  - sales.tab_order_id: every round creates one sale per service (Restauration for the food, Bar
 *    for the drinks, at the price of the moment), so the turnover per service stays apart and the
 *    sales lists, Recettes, Pilotage and « À encaisser » show them as any other sale.
 *  - A « Serveur / Serveuse » role (orders + cashing them); the Réception may take orders too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_tabs', function (Blueprint $table) {
            $table->id();
            $table->string('label', 120);
            $table->string('status', 20)->default('ouverte')->index();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('tab_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_tab_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('a_servir')->index();
            $table->timestamp('served_at')->nullable();
            $table->foreignId('served_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('tab_order_id')->nullable()->after('reservation_id')->constrained()->nullOnDelete();
        });

        // Hardcoded on purpose: a migration is a snapshot and must not change if the enum does later.
        $now = now();
        if (! DB::table('roles')->where('slug', 'serveur')->exists()) {
            $waiterId = DB::table('roles')->insertGetId([
                'name' => 'Serveur / Serveuse',
                'slug' => 'serveur',
                'description' => 'Restaurant et bar : prend les commandes des clients, les sert et les encaisse.',
                'is_system' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('permission_role')->insert([
                ['role_id' => $waiterId, 'permission' => 'orders.manage'],
                ['role_id' => $waiterId, 'permission' => 'payments.create'],
            ]);
        }
        $receptionId = DB::table('roles')->where('slug', 'reception')->value('id');
        if ($receptionId && ! DB::table('permission_role')->where('role_id', $receptionId)->where('permission', 'orders.manage')->exists()) {
            DB::table('permission_role')->insert(['role_id' => $receptionId, 'permission' => 'orders.manage']);
        }
    }

    public function down(): void
    {
        DB::table('permission_role')->where('permission', 'orders.manage')->delete();
        $waiterId = DB::table('roles')->where('slug', 'serveur')->value('id');
        if ($waiterId && ! DB::table('users')->where('role_id', $waiterId)->exists()) {
            DB::table('permission_role')->where('role_id', $waiterId)->delete();
            DB::table('roles')->where('id', $waiterId)->delete();
        }
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tab_order_id');
        });
        Schema::dropIfExists('tab_orders');
        Schema::dropIfExists('order_tabs');
    }
};
