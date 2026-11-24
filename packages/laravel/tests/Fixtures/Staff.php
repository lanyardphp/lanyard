<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A host's second user table, behind a provider, guard and password broker
 * of its own (staff), whose IDs are the users table's too: tests give a
 * staff member the ID of the web person they're meant to share it with.
 *
 * @property string $email
 */
class Staff extends Authenticatable
{
    use TwoFactorAuthenticatable;

    protected $table = 'staff';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }

    public static function createTable(): void
    {
        Schema::create('staff', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamps();
        });
    }
}
