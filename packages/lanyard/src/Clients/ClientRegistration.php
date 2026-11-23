<?php

namespace Lanyard\Clients;

use Carbon\CarbonInterval;
use Lanyard\Access\ClientAccess;
use SensitiveParameter;

/**
 * A relying party as an admin registers it (Clients::register()), built by
 * ClientRegistrations::make(). Clients::register() checks it again, so one
 * built by hand that doesn't hold up is never stored. Signing people in is
 * all it gets unless more is asked for.
 */
final readonly class ClientRegistration
{
    public const array DEFAULT_SCOPES = ['openid', 'email', 'profile'];

    /**
     * @param  list<string>  $redirectUris
     * @param  list<string>  $postLogoutRedirectUris
     * @param  list<string>  $scopes
     * @param  ClientAccess|null  $access  null keeps a registered client's, and makes a new one assigned
     * @param  bool|null  $requestable  null keeps a registered client's, and makes a new one not requestable
     * @param  string|null  $minAcr  null keeps a registered client's, and gives a new one no minimum level of its own
     * @param  array<string, string>|null  $claimMap  claim name => path on the host's user model (MappedClaims); null keeps a registered client's, and gives a new one none
     * @param  string|null  $initiateLoginUri  where the launcher sends someone to sign in (OIDC Core 4); null keeps a registered client's, and gives a new one none
     * @param  string|null  $secret  null for a public client, which has none
     * @param  bool  $public  a client that can't keep a secret (a native or browser app): no secret, PKCE always, no tokens of its own
     * @param  list<string>|null  $resources  the protected resources it owns (Resources); null keeps a registered client's, and gives a new one none
     */
    public function __construct(
        public string $name,
        public array $redirectUris,
        public array $postLogoutRedirectUris,
        public ?string $backchannelLogoutUri,
        public array $scopes,
        public bool $clientCredentials,
        public ?string $sector,
        public bool $pkceOptional,
        public string $id,
        #[SensitiveParameter] public ?string $secret,
        public ?CarbonInterval $keepPreviousSecretFor,
        public ?ClientAccess $access,
        public ?bool $requestable,
        public ?string $minAcr,
        public ?array $claimMap,
        public ?string $initiateLoginUri,
        public bool $public = false,
        public ?array $resources = null,
    ) {}

    /** @return list<string> */
    public function grantTypes(): array
    {
        return $this->clientCredentials ? ['authorization_code', 'client_credentials'] : ['authorization_code'];
    }
}
