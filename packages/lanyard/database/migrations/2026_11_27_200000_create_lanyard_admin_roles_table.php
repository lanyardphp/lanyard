<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * Who may take which admin role (Lanyard\Admin\AdminRoles), a row per
 * eligibility: the person, the role, and what it covers (scope_type
 * "everything" with an empty scope_id, or "group" or "client" with that
 * group's or client's ID), and who granted it, null for an operator or the
 * host's code. activated_at, active_until and active_reason are set while
 * it's activated and cleared when it ends; break_glass marks an owner
 * activation made from the shell. The history is the audit log.
 *
 * activated_at and active_until are in UTC (Lanyard\Support\UtcDateTime),
 * as dateTime columns, which no database converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('admin_roles'), function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('role', 32);
            $table->string('scope_type', 16);
            $table->string('scope_id')->default('');
            $table->string('granted_by')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('active_until')->nullable();
            $table->text('active_reason')->nullable();
            $table->boolean('break_glass')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'role', 'scope_type', 'scope_id']);
            $table->index('active_until');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('admin_roles'));
    }
};
