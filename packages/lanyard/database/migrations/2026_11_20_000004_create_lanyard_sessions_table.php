<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * An IdP session: the host session clients were given tokens in, under an
 * ID of its own, since the host's handle may change when the session moves.
 * handle_hash finds it by the current handle (its SHA-256); encrypted_handle
 * is the handle itself, encrypted with LANYARD_SECRETS, to ask the host later
 * whether it still lives. Both are cleared when the session ends, so a hash
 * is only ever on a live session.
 *
 * Its times are in UTC (Lanyard\Support\UtcDateTime), as dateTime columns,
 * which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('sessions'), function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->char('handle_hash', 64)->nullable()->unique();
            $table->text('encrypted_handle')->nullable();
            $table->unsignedBigInteger('authenticated_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('sessions'));
    }
};
