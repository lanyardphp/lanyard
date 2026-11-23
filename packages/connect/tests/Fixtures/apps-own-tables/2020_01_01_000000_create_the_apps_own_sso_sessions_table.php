<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An app's own sso_sessions table, from an SSO it had before the connector. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sso_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_sessions');
    }
};
