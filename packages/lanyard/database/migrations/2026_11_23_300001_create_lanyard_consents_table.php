<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The scopes a person allowed a client, for one resource or for none
 * (resource '', so the unique index holds on every database, where NULLs
 * would never collide). Lanyard\Consent\Consents reads and writes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('consents'), function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('resource')->default('');
            $table->json('scopes');
            $table->timestamps();

            $table->unique(['user_id', 'client_id', 'resource']);
            $table->index('client_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('consents'));
    }
};
