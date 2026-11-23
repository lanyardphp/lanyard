<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who signed in to which client, under the subject the client knows them by,
 * and the scopes their latest sign in there granted (null: none beyond openid).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('grants'), function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('sub');
            $table->json('scopes')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
            $table->unique(['client_id', 'sub']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('grants'));
    }
};
