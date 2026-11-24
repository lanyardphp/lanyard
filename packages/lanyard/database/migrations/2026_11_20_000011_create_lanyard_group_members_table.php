<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who is in which group, until expires_at when that's set. ended_at is when
 * the sweep acted on the expiry; an expired row stays for access reviews.
 * added_by is who added them, null for an operator or the host's code.
 *
 * expires_at and ended_at are in UTC (Lanyard\Support\UtcDateTime), as
 * dateTime columns, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('group_members'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained(Lanyard::table('groups'))->cascadeOnDelete();
            $table->string('user_id');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('added_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['group_id', 'user_id']);
            $table->index('user_id');
            $table->index(['ended_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('group_members'));
    }
};
