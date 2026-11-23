<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Each refresh token carries what it was issued for, copied to the next one
 * at every refresh: its chain (every token rotated from one sign in), the
 * client, the person, the scopes, the level, the IdP session it dies with
 * and the resource. context holds the rest of the sign in (auth_time, amr,
 * the claims request), encrypted. used_at: set once, by the refresh that
 * used it; a second use is a reuse. client_id and resource are indexed as
 * an access token's are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('refresh_tokens'), function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->string('idp_session_id', 40)->nullable()->index();
            $table->string('resource')->nullable()->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at');
            $table->string('chain_id', 40)->nullable()->index();
            $table->string('client_id')->nullable()->index();
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('user_id')->nullable()->index();
            $table->json('scopes')->nullable();
            $table->string('acr')->nullable();
            $table->text('context')->nullable();
            $table->dateTime('used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('refresh_tokens'));
    }
};
