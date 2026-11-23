<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A host session: one sign-in on Laravel's own auth, found by the SHA-256 of
 * its handle, which only the browser's Laravel session holds. Times are Unix
 * times on Laravel's clock. password_verified_at is the last time the
 * password was proved in it (the sign in itself, or a confirmation since),
 * null when none was seen: a "remember me" resume, or a browser signed in
 * before the adapter was installed. proofs is what the host recorded beyond
 * the password (Proofs), as JSON, null for none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('host_sessions'), function (Blueprint $table) {
            $table->char('handle_hash', 64)->primary();
            $table->string('user_id')->index();
            $table->unsignedBigInteger('signed_in_at');
            $table->unsignedBigInteger('password_verified_at')->nullable();
            $table->text('proofs')->nullable();
            $table->unsignedBigInteger('last_seen_at');
            $table->unsignedBigInteger('ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('host_sessions'));
    }
};
