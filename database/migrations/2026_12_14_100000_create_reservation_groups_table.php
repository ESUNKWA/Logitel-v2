<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Group bookings (client request, 2026-12-14, step 1): a company books several rooms for its
 * staff in one operation. A `reservation_groups` row ties together ordinary réservations (one per
 * room, each with its own invoice — client decision A), created at once with rooms picked
 * automatically by type. `requested_lines` keeps what was asked (type, quantity, arrival,
 * duration) next to what could be booked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_groups', function (Blueprint $table) {
            $table->id();
            // The company (a client « personne morale »); never deleted while it has files.
            $table->foreignId('guest_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('expected_people');
            $table->string('pricing_mode', 20);
            $table->json('requested_lines');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->foreignId('reservation_group_id')->nullable()->after('guest_id')
                ->constrained('reservation_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reservation_group_id');
        });
        Schema::dropIfExists('reservation_groups');
    }
};
