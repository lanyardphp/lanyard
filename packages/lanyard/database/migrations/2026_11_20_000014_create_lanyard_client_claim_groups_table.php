<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The groups a client's groups claim may name, by ID, so a rename or a
 * group deleted and made again can't change what it sees. A client that
 * names none (clients.claim_groups_named) sees the groups assigned to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('client_claim_groups'), function (Blueprint $table) {
            $table->id();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->foreignId('group_id')->constrained(Lanyard::table('groups'))->cascadeOnDelete();

            $table->unique(['client_id', 'group_id']);
            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('client_claim_groups'));
    }
};
