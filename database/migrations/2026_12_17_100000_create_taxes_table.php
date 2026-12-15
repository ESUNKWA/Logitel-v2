<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Taxes and fees configured by the manager (client request, 2026-12-16): added on top of the
 * price. Each file keeps a snapshot of the taxes in force when it was made (reservations.tax_rules)
 * and each invoice its computed lines (invoices.tax_lines), so changing or deactivating a tax never
 * changes an existing invoice. Nothing changes for existing data (no tax, 0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 500)->nullable();
            $table->string('calculation', 20);      // pourcentage | montant
            $table->decimal('value', 12, 2);
            $table->string('base', 20)->nullable(); // fixed amount: facture | unite | personne_unite
            $table->json('departments');            // Department values
            $table->json('modes')->nullable();      // PricingMode values (hébergement), null = every formula
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->json('tax_rules')->nullable()->after('total_amount');
            $table->decimal('tax_amount', 12, 2)->default(0)->after('tax_rules');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->json('tax_lines')->nullable()->after('amount');
            $table->decimal('tax_amount', 12, 2)->default(0)->after('tax_lines');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['tax_lines', 'tax_amount']);
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['tax_rules', 'tax_amount']);
        });
        Schema::dropIfExists('taxes');
    }
};
