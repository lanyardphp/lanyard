<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A flat group of people, which clients can be assigned to. Its name never
 * changes, since the groups claim sends it (lowercase letters, digits, "-"
 * and "_", checked by the API); a rename changes the display name. min_acr
 * is the least level its members sign in to any client at (null: none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('groups'), function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('display_name');
            $table->string('min_acr')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('groups'));
    }
};
