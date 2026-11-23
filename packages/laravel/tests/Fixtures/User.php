<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A host's user model, on Testbench's users table.
 *
 * @property string $email
 */
class User extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }

    public static function fixture(string $name = 'Ada'): static
    {
        return static::query()->create([
            'name' => $name,
            'email' => strtolower($name).'-'.static::query()->withoutGlobalScopes()->count().'@example.test',
            'password' => 'password',
        ]);
    }
}
