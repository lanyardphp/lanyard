<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * When a client was retired (Lanyard\Clients\Clients::retire()), which also
 * sets revoked; null for one that never was, or was revoked before this
 * column. In UTC (Lanyard\Support\UtcDateTime), as a dateTime column, which
 * no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Lanyard::table('clients'), function (Blueprint $table) {
            $table->dateTime('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(Lanyard::table('clients'), function (Blueprint $table) {
            $table->dropColumn('revoked_at');
        });
    }
};
