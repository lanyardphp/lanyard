<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * What a token dies with: its IdP session, or its code redeemed again.
 * resource: the protected resource it is only good at (RFC 8707); null is
 * the provider itself, the only audience so far. client_id and resource
 * are indexed for the tokens that work at a client (Revocations).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('access_tokens'), function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->string('user_id')->nullable()->index();
            $table->string('client_id')->index();
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->json('scopes');
            $table->boolean('revoked');
            $table->dateTime('expires_at');
            $table->string('idp_session_id', 40)->nullable()->index();
            $table->char('auth_code_id', 80)->nullable()->index();
            $table->json('claims_request')->nullable();
            $table->string('resource')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('access_tokens'));
    }
};
