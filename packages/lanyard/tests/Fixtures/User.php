<?php

namespace Lanyard\Tests\Fixtures;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A host's user model, on Testbench's users table.
 *
 * @property string $email
 */
class User extends Authenticatable implements MustVerifyEmail
{
    protected $table = 'users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed'];
    }

    public static function fixture(string $name = 'Ada'): static
    {
        return static::query()->create([
            'name' => $name,
            'email' => strtolower($name).'-'.static::query()->count().'@example.test',
            'email_verified_at' => now(),
            'password' => 'password',
        ]);
    }
}
