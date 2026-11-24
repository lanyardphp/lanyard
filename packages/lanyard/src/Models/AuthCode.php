<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;
use Lanyard\Support\UtcDateTime;

/**
 * An authorization code, with the OpenID Connect context of the request it
 * answered (Lanyard\OAuth\Repositories\AuthCodeRepository).
 *
 * @property string $id
 * @property string $user_id
 * @property string $client_id
 * @property list<string> $scopes
 * @property bool $revoked
 * @property CarbonInterface $expires_at stored in UTC (UtcDateTime), read in the app's zone
 * @property string|null $context JSON
 * @property string|null $resource the protected resource its token is bound to; null: this provider
 */
class AuthCode extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    public function getTable(): string
    {
        return Lanyard::table('auth_codes');
    }

    protected function casts(): array
    {
        return ['scopes' => 'array', 'revoked' => 'boolean', 'expires_at' => UtcDateTime::class];
    }
}
