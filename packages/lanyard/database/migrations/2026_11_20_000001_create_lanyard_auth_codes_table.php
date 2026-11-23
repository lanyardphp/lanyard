<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * An authorization code. context: what the authorize request said and how
 * the person was verified, for the token endpoint to read back from the code.
 * resource: the protected resource (RFC 8707) its token is bound to; null is
 * this provider itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('auth_codes'), function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->string('user_id')->index();
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->json('scopes');
            $table->boolean('revoked');
            $table->dateTime('expires_at');
            $table->text('context')->nullable();
            $table->string('resource')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('auth_codes'));
    }
};
