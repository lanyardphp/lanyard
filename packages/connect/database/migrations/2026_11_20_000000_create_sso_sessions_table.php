<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * Which local session belongs to which provider session, so a back-channel
 * logout can end it on any session driver. sid is null for a provider that
 * gave none; sub is null only on rows written before it was kept.
 * step_up_lapsed_at is when the provider said the session's assurance fell,
 * a Unix time on its clock (compared with auth_time), so
 * RequireRecentVerification asks again. created_at and updated_at are in
 * UTC whatever app.timezone is (SsoSessions), so a logout finds the
 * sessions that began before it across a daylight-saving change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Config::string('lanyard-connect.tables.sessions'), function (Blueprint $table) {
            $table->id();
            $table->string('provider', 64)->default('default');
            $table->string('sub')->nullable();
            $table->string('sid')->nullable();
            $table->string('session_id')->unique();
            $table->unsignedBigInteger('step_up_lapsed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->nullable();

            $table->index(['provider', 'sid']);
            $table->index(['provider', 'sub']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Config::string('lanyard-connect.tables.sessions'));
    }
};
