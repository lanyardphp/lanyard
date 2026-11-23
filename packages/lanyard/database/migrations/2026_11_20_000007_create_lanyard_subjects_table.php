<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who a person is to the clients of one sector (a client's sector, or else
 * its own ID): random, so nothing links two sectors' subjects or a subject
 * to the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('subjects'), function (Blueprint $table) {
            $table->id();
            $table->string('sector');
            $table->string('user_id');
            $table->string('sub', 64);
            $table->timestamps();

            $table->unique(['sector', 'user_id']);
            $table->unique(['sector', 'sub']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('subjects'));
    }
};
