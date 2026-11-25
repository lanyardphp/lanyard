<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who may use a client that isn't open to everyone: a group (group_id) or a
 * person (user_id), never both, until expires_at when that's set. ended_at
 * is when the sweep acted on the expiry. requested_by and approved_by come
 * from an approved access request.
 *
 * expires_at and ended_at are in UTC (Lanyard\Support\UtcDateTime), as
 * dateTime columns, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('client_assignments'), function (Blueprint $table) {
            $table->id();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained(Lanyard::table('groups'))->cascadeOnDelete();
            $table->string('user_id')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('requested_by')->nullable();
            $table->string('approved_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['client_id', 'group_id']);
            $table->unique(['client_id', 'user_id']);
            $table->index('group_id');
            $table->index('user_id');
            $table->index(['ended_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('client_assignments'));
    }
};
