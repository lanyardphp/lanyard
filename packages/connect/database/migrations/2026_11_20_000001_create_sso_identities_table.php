<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * A shadow user per (issuer, sub), the only pair that identifies a person
 * across providers (OIDC Core 5.7). Unused when the users table holds the
 * subject itself (users.subject_column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Config::string('lanyard-connect.tables.identities'), function (Blueprint $table) {
            $table->id();
            $table->string('issuer');
            $table->string('sub');
            $table->string('user_id')->index();
            $table->timestamps();

            $table->unique(['issuer', 'sub']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Config::string('lanyard-connect.tables.identities'));
    }
};
