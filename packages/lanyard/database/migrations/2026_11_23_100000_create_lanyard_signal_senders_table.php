<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who may send the IdP security event tokens (Lanyard\Signals\Senders):
 * each sender by the iss its SETs carry, its public keys (a JWKS URI or
 * the JWKS inline), the event types it may send, and how it names people.
 * An app sender is bound to its client, and goes with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('signal_senders'), function (Blueprint $table) {
            $table->id();
            $table->string('issuer')->unique();
            $table->string('client_id')->nullable();
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('jwks_uri', 2048)->nullable();
            $table->text('jwks')->nullable();
            $table->json('event_types');
            $table->boolean('email_subjects')->default(false);
            $table->timestamps();

            $table->index('client_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('signal_senders'));
    }
};
