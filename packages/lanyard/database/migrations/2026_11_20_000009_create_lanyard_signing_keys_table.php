<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Lanyard's own keys for ID and logout tokens. kid is the public key's RFC
 * 7638 thumbprint; private_key is encrypted with LANYARD_SECRETS.
 *
 * retired_at is in UTC (Lanyard\Support\UtcDateTime), as a dateTime
 * column, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('signing_keys'), function (Blueprint $table) {
            $table->string('kid', 64)->primary();
            $table->string('state', 16)->index();
            $table->text('public_key');
            $table->text('private_key');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
        });

        // At most one current and one next, whatever runs at once.
        Schema::getConnection()->statement("create unique index {$this->indexName('signing_keys_one_current_one_next')} on {$this->tableName('signing_keys')} ((case when state in ('current', 'next') then state end))");
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('signing_keys'));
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
