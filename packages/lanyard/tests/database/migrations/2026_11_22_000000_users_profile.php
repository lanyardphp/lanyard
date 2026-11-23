<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** More of a host's user to map claims from (Fixtures\UserWithProfile): a profile, a note and a manager. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('profile')->nullable();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable();
        });
    }
};
