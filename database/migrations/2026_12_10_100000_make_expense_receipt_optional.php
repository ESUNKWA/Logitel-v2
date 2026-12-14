<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The expense receipt (« justificatif ») is no longer mandatory (client request, 2026-12-10): an
 * expense may be recorded without one. Existing expenses keep theirs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('receipt_path', 255)->nullable()->change();
            $table->string('receipt_mime', 60)->nullable()->change();
        });
    }

    /** Back to mandatory: only possible while every expense still has a receipt. */
    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('receipt_path', 255)->nullable(false)->change();
            $table->string('receipt_mime', 60)->nullable(false)->change();
        });
    }
};
