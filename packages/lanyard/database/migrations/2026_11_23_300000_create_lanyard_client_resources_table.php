<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A protected resource (RFC 8707) a client owns, named by its URI, which an
 * agent's token can be bound to (access_tokens.resource). Each is one
 * client's, matched exactly (Lanyard\Clients\Resources).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('client_resources'), function (Blueprint $table) {
            $table->id();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('resource')->unique();

            $table->index('client_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('client_resources'));
    }
};
