<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A shadow user: the IdP's pairwise subject for this app and nothing else.
 * With the app's own login on (auth.local_login), a user of that login also
 * has a name, an email and a password, and a sub once they connect SSO.
 *
 * @property int $id
 * @property string|null $sub null only for a user of the app's own login who never connected SSO
 * @property-read string|null $email stored for a user of the app's own login, else from the ID token, for the signed-in user only
 * @property-read string|null $name the same
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_confirmed_at
 */
#[Fillable(['sub', 'name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    protected $rememberTokenName = '';

    /** @return BelongsToMany<Team, $this> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)->withTimestamps();
    }

    /**
     * The stored address first: lanyard/connect's SSO-domain checks read it.
     *
     * @return Attribute<string|null, never>
     */
    protected function email(): Attribute
    {
        return Attribute::get(fn (?string $stored) => $stored ?? $this->textClaim('email'));
    }

    /** @return Attribute<string|null, never> */
    protected function name(): Attribute
    {
        return Attribute::get(fn (?string $stored) => $stored ?? $this->textClaim('name'));
    }

    /** A claim from the current session's ID token, if this is the signed-in user. */
    public function claim(string $name): mixed
    {
        return Auth::id() === $this->id ? session("oidc.claims.{$name}") : null;
    }

    /** The IdP's JSON decides a claim's type, so anything but text reads as missing. */
    private function textClaim(string $name): ?string
    {
        $value = $this->claim($name);

        return is_string($value) ? $value : null;
    }
}
