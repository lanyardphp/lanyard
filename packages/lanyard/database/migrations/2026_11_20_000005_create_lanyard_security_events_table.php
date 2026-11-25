<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A security event: something that happened to one IdP session, to one
 * person's access to one client, to one person, or to one stream, that
 * clients are told about. Its txn is shared by every token it causes.
 *
 * Its times are in UTC (Lanyard\Support\UtcDateTime), as dateTime columns,
 * which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('security_events'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type', 32);
            $table->string('target_type', 16);
            $table->string('idp_session_id', 40)->nullable();
            $table->string('user_id')->nullable();
            $table->string('client_id')->nullable();
            $table->string('stream_id')->nullable();
            $table->uuid('txn');
            $table->string('initiator', 16)->nullable();
            $table->json('reason')->nullable();
            $table->dateTime('occurred_at')->index();
            $table->dateTime('created_at')->nullable();

            // Each ended session's clients are owed its event, found by session.
            $table->index(['idp_session_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('security_events'));
    }
};
