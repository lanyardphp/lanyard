<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The outbox: what each security event owes each client, over one channel
 * (backchannel, ssf_push or ssf_poll), until it is delivered or given up on.
 * A back-channel delivery is for one session-client row
 * (Lanyard\SecurityEvents\LogoutDeliveries): its logout token is minted
 * anew for each attempt, under the one jti. An SSF delivery keeps its SET,
 * signed once, in token.
 *
 * Its times are in UTC (Lanyard\Support\UtcDateTime), as dateTime columns,
 * which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('event_deliveries'), function (Blueprint $table) {
            $table->id();
            $table->ulid('event_id');
            $table->foreign('event_id')->references('id')->on(Lanyard::table('security_events'))->cascadeOnDelete();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('channel', 16);
            $table->foreignId('session_client_id')->nullable()->constrained(Lanyard::table('session_clients'))->cascadeOnDelete();
            $table->string('stream_id')->nullable();
            $table->uuid('jti')->nullable()->unique();
            $table->text('token')->nullable();
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            // One logout token per session-client row an event ends. SSF rows
            // have no such row, and nulls never collide. Named, as the
            // default name is past MySQL's 64 characters.
            $table->unique(['session_client_id', 'event_id', 'channel'], $this->indexName('event_deliveries_one_per_session_client'));
            $table->index(['status', 'updated_at']);
        });

        // One delivery per event, client and SSF channel. An expression
        // index, which SQLite, PostgreSQL and MySQL all take.
        Schema::getConnection()->statement("create unique index {$this->indexName('event_deliveries_one_per_client')} on {$this->tableName('event_deliveries')} (event_id, client_id, channel, (case when channel <> 'backchannel' then 1 end))");
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('event_deliveries'));
    }

    /**
     * As the database knows it: with the host connection's own prefix in
     * front, which Schema and the query builder add and a raw statement doesn't.
     */
    private function tableName(string $name): string
    {
        return Schema::getConnection()->getTablePrefix().Lanyard::table($name);
    }

    /** With the connection's prefix only when it prefixes indexes (prefix_indexes), as Schema's index names are. */
    private function indexName(string $name): string
    {
        $connection = Schema::getConnection();

        return ($connection->getConfig('prefix_indexes') ? $connection->getTablePrefix() : '').Lanyard::table($name);
    }
};
