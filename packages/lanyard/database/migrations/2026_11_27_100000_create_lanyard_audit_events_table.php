<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * The audit log (Lanyard\Audit\AuditLog, the only code that writes it): who
 * did what, about whom, at which client or group, by ID. No foreign keys, so
 * a row outlives the person, client or group it names; names are looked up
 * when it's shown. actor_id is null for an operator, the host's code or the
 * system. Read newest first (by id) with one filter at a time, so each filter
 * column is indexed with id; occurred_at for the pruning.
 *
 * occurred_at is in UTC (Lanyard\Support\UtcDateTime), as a dateTime column,
 * which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('audit_events'), function (Blueprint $table) {
            $table->id();
            $table->dateTime('occurred_at');
            $table->string('actor_id')->nullable();
            $table->string('action', 64);
            $table->string('user_id')->nullable();
            $table->string('client_id')->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            // JSON, kept as written: MySQL's json type reorders an object's keys.
            $table->text('details');
            $table->text('reason')->nullable();

            $table->index('occurred_at');
            $table->index(['action', 'id']);
            $table->index(['actor_id', 'id']);
            $table->index(['user_id', 'id']);
            $table->index(['client_id', 'id']);
            $table->index(['group_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('audit_events'));
    }
};
