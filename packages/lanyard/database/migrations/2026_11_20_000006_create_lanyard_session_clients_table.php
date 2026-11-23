<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Which clients got tokens in which IdP session, under which sid. Once a
 * security event owes the client a logout token, the row names that event
 * and its delivery is in event_deliveries
 * (Lanyard\SecurityEvents\LogoutDeliveries); both are deleted once
 * delivered, and go with the event when a failed one is pruned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('session_clients'), function (Blueprint $table) {
            $table->id();
            $table->string('idp_session_id', 40);
            $table->foreign('idp_session_id')->references('id')->on(Lanyard::table('sessions'))->cascadeOnDelete();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('sid', 64);
            $table->string('sub');
            // The level the client was last told the session is at: its ID
            // token's acr, or an assurance-level-change since (SecurityEvents::levelTold()).
            $table->string('acr')->nullable();
            // Null while live. Cascading: a row whose event is pruned would
            // otherwise be live again, under its old sid.
            $table->ulid('security_event_id')->nullable();
            $table->foreign('security_event_id')->references('id')->on(Lanyard::table('security_events'))->cascadeOnDelete();
            $table->timestamps();

            $table->index('sid');
        });

        // One live row per session and client, and any number owed a logout
        // token: a person who signs in to a client again while its logout
        // token for that session is still on its way gets a new sid. An
        // expression index, which SQLite, PostgreSQL and MySQL all take.
        Schema::getConnection()->statement("create unique index {$this->indexName('session_clients_one_live')} on {$this->tableName('session_clients')} (idp_session_id, client_id, (case when security_event_id is null then 1 end))");
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('session_clients'));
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
