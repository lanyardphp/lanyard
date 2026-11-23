<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The standard profile claims (OIDC Core 5.1) a person has besides
        // their name: given_name, birthdate, locale... (App\Lanyard\ProfileClaims).
        Schema::table('users', function (Blueprint $table) {
            $table->json('profile_claims')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('profile_claims'));
    }
};
