<?php

namespace Lanyard\Directory\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** A host's user model, notifiable, on Testbench's users table. */
class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }

    public static function fixture(string $name, string $email): static
    {
        return static::query()->create(['name' => $name, 'email' => $email, 'password' => 'password']);
    }
}
