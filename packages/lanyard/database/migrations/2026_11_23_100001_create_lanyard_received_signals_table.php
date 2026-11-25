<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The security event tokens the IdP accepted (Lanyard\Signals\ReceivedSignals),
 * each jti once per sender's issuer, so a replay has no second effect: its
 * SHA-256, so jtis that differ only in case stay apart on MySQL too. Kept
 * while a SET with that iat would still be accepted (lanyard.signals.max_age),
 * then pruned. By issuer, not the sender's row, so removing a sender and
 * adding it again doesn't open its old SETs to replay.
 *
 * Its times are in UTC (Lanyard\Support\UtcDateTime), as dateTime columns,
 * which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('received_signals'), function (Blueprint $table) {
            $table->id();
            $table->string('issuer');
            $table->char('jti_hash', 64);
            $table->dateTime('issued_at');
            $table->dateTime('received_at');

            $table->unique(['issuer', 'jti_hash']);
            $table->index('issued_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('received_signals'));
    }
};
