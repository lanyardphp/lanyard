<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;
use Lanyard\Support\UtcDateTime;

/**
 * An access token's row; the token itself is opaque (Lanyard\OAuth\OpaqueAccessToken).
 *
 * @property string $id
 * @property string|null $user_id null for a client's own token (client credentials)
 * @property string $client_id
 * @property list<string> $scopes
 * @property bool $revoked
 * @property CarbonInterface $expires_at stored in UTC (UtcDateTime), read in the app's zone
 * @property string|null $idp_session_id the IdP session it dies with
 * @property string|null $auth_code_id the code it was redeemed from
 * @property array<string, mixed>|null $claims_request
 * @property string|null $resource the protected resource it is only good at; null: this provider
 * @property CarbonInterface $created_at
 */
class AccessToken extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public function getTable(): string
    {
        return Lanyard::table('access_tokens');
    }

    protected function casts(): array
    {
        return ['scopes' => 'array', 'revoked' => 'boolean', 'expires_at' => UtcDateTime::class, 'claims_request' => 'array'];
    }

    public function isForAUser(): bool
    {
        return $this->user_id !== null;
    }
}
