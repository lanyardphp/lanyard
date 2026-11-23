<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A client's SSF stream (SSF 1.0 section 8.1.1), one per client
 * (Lanyard\SecurityEvents\Streams): push to the client's endpoint_url, with
 * the authorization header it asked for, encrypted; or poll. events_requested
 * is what was asked for, events_delivered what it gets; subject_format how its
 * SETs name people (complex or iss_sub); status enabled, paused or disabled,
 * with a reason; created_by an operator or the receiver itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('streams'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('client_id')->unique();
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('delivery_method', 32);
            $table->string('endpoint_url')->nullable();
            $table->text('authorization_header')->nullable();
            $table->json('events_requested');
            $table->json('events_delivered');
            $table->string('subject_format', 16)->default('complex');
            $table->string('status', 16)->default('enabled');
            $table->string('status_reason')->nullable();
            $table->string('created_by', 16);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('streams'));
    }
};
