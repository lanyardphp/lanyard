<?php

namespace Lanyard\Keyring\Tests\Fixtures;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Keyring\Concerns\HasKeyring;
use Keyring\Models\Authenticator;

/**
 * A Keyring app's user model, on Testbench's users table, soft deleting.
 *
 * @property string $email
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use HasKeyring, SoftDeletes;

    /** A key's model, as an attestation names it. */
    public const string AAGUID = '2fc0579f-8113-47ea-b116-bb5a8db9202a';

    protected $table = 'users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed'];
    }

    /** Someone with a password and an attested security key: every level Keyring has is within reach. */
    public static function fixture(string $name = 'Ada'): static
    {
        $user = static::withPasswordOnly($name);

        Authenticator::factory()->securityKey()->attested(self::AAGUID)->default()->for($user, 'authenticatable')->create();

        return $user;
    }

    public static function withPasswordOnly(string $name = 'Ada'): static
    {
        return static::query()->create([
            'name' => $name,
            'email' => strtolower($name).'-'.static::withTrashed()->count().'@example.test',
            'email_verified_at' => now(),
            'password' => 'password',
        ]);
    }
}
