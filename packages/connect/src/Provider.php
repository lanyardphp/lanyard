<?php

namespace Lanyard\Connect;

/** One OpenID provider from config/lanyard-connect.php, as Providers reads it. */
final readonly class Provider
{
    /**
     * @param  list<string>  $scopes
     * @param  array<string, string>|null  $acrMap  the provider's acr values, mapped to this app's
     */
    public function __construct(
        public string $name,
        public Profile $profile,
        public string $issuer,
        public string $clientId,
        public string $clientSecret,
        public array $scopes,
        public ?string $caBundle,
        public int $leeway,
        public int $maxTokenAge,
        public int $cacheTtl,
        private bool $logoutTokenExp,
        private ?array $acrMap,
        public string $directoryPath,
        public int $directoryCacheTtl,
        public bool $linksByVerifiedEmail,
    ) {}

    /** Back-Channel Logout 1.0 requires exp; only a standard provider may be let off. */
    public function requiresLogoutTokenExp(): bool
    {
        return $this->logoutTokenExp || $this->profile === Profile::Lanyard;
    }

    /** The provider's acr value as this app names it, or null for one it doesn't know. */
    public function acr(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $known = $this->acrMap ?? $this->profile->acrValues();

        return $known === null ? $value : ($known[$value] ?? null);
    }
}
