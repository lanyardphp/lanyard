<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * One-off access reviews (Lanyard\Access\AccessReviews): of one group's
 * members (group_id) or of the people assigned to one client (client_id),
 * never both, started by started_by (null for an operator or the host's
 * code) and open until deadline. The items are its people
 * (access_review_items). It goes with its group or client.
 *
 * started_at and deadline are in UTC (Lanyard\Support\UtcDateTime), as
 * dateTime columns, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('access_reviews'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->nullable()->constrained(Lanyard::table('groups'))->cascadeOnDelete();
            $table->string('client_id')->nullable();
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('started_by')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('deadline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('access_reviews'));
    }
};
