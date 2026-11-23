<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;

/**
 * A refresh token's row, written by RefreshTokenRepository with every
 * column filled; the token as the client holds it is RefreshTokens::format().
 *
 * @property string $id
 * @property string $access_token_id
 * @property string|null $idp_session_id
 * @property string|null $resource
 * @property bool $revoked
 * @property CarbonInterface $expires_at
 * @property string $chain_id
 * @property string $client_id
 * @property string $user_id
 * @property list<string> $scopes
 * @property string $acr
 * @property string $context encrypted (RefreshTokens::contextOf())
 * @property CarbonInterface|null $used_at
 */
class RefreshToken extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    public function getTable(): string
    {
        return Lanyard::table('refresh_tokens');
    }

    protected function casts(): array
    {
        return ['revoked' => 'boolean', 'expires_at' => 'datetime', 'scopes' => 'array', 'used_at' => 'datetime'];
    }
}
