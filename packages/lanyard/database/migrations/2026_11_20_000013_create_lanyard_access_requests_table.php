<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A person asking to use a client: pending, approved or denied, by whom and
 * when, with the decision's reason and the expiry an approval gave the
 * access (access_expires_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('access_requests'), function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('client_id');
            $table->foreign('client_id')->references('id')->on(Lanyard::table('clients'))->cascadeOnDelete();
            $table->string('reason', 500)->nullable();
            $table->string('state', 16)->default('pending');
            $table->string('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'client_id']);
            $table->index(['client_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('access_requests'));
    }
};
