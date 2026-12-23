<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The people an access review fixed at its start, one row each, with their
 * last sign in then (last_sign_in_at, at last_sign_in_client_id; both null
 * for never) and, once decided, the decision ("keep" or "remove"), who made
 * it (null for an operator or the host's code) and when. decided_at is set
 * once, by one conditional update, so of two decisions at once one is made.
 * The reviewer's reason is in the audit log's review_decided row. Rows go
 * with their review, and with the person when the host deletes them.
 *
 * last_sign_in_at and decided_at are in UTC (Lanyard\Support\UtcDateTime),
 * as dateTime columns, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('access_review_items'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained(Lanyard::table('access_reviews'))->cascadeOnDelete();
            $table->string('user_id');
            $table->dateTime('last_sign_in_at')->nullable();
            $table->string('last_sign_in_client_id')->nullable();
            $table->string('decision', 16)->nullable();
            $table->string('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();

            $table->unique(['review_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('access_review_items'));
    }
};
