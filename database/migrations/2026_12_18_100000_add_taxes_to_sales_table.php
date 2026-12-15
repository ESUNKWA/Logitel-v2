<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Taxes, step 2 (client request, 2026-12-16): sales (restaurant, bar, beach & pool) and room
 * bookings (events) keep the taxes in force when recorded, like the stays (reservations.tax_rules).
 * Existing sales: none, 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->json('tax_rules')->nullable()->after('total_amount');
            $table->decimal('tax_amount', 12, 2)->default(0)->after('tax_rules');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['tax_rules', 'tax_amount']);
        });
    }
};
