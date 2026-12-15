<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Group bookings, step 2 (client request, 2026-12-15): when an employee of the company arrives,
 * one of the group's rooms is attributed to him or her. The company stays the client (payer) of
 * the room; the employee is recorded as its occupant — a client record (natural person) — set
 * only by App\Support\GroupBooking::attribute(). The Guest model refuses to delete a client who
 * occupies a file; nullOnDelete only keeps raw deletions (corbeille) from failing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->foreignId('occupant_guest_id')->nullable()->after('reservation_group_id')
                ->constrained('guests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('occupant_guest_id');
        });
    }
};
