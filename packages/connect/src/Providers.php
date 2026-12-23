<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Config\Repository;

/**
 * The OpenID providers in config/lanyard-connect.php, each read when it's
 * asked for, so a changed config is never served stale. Outside local and
 * testing an issuer has to be https.
 *
 * @internal
 */
final readonly class Providers
{
    private const array DEFAULTS = [
        'profile' => 'standard',
        'scopes' => ['openid', 'email', 'profile'],
        'ca_bundle' => null,
        'leeway' => 30,
        'max_token_age' => 600,
        'cache_ttl' => 3600,
        'logout_token_exp' => true,
        'acr' => null,
        'directory' => ['path' => '/api/directory', 'cache_ttl' => 300],
        'link_by_verified_email' => false,
    ];

    public function __construct(private Repository $config, private HttpsRequirement $https) {}

    /** The provider by this name; the default one without a name. */
    public function named(?string $name = null): Provider
    {
        $name ??= $this->defaultName();
        $config = $this->config->get("lanyard-connect.providers.{$name}");

        if (! is_array($config)) {
            throw ConnectMisconfigured::unknownProvider($name);
        }

        $config = [...self::DEFAULTS, ...$config];

        foreach (['issuer', 'client_id', 'client_secret'] as $key) {
            if (! is_string($config[$key] ?? null) || $config[$key] === '') {
                throw ConnectMisconfigured::incompleteProvider($name);
            }
        }

        if (! $this->https->allows($config['issuer'])) {
            throw ConnectMisconfigured::insecureIssuer($name);
        }

        $profile = is_string($config['profile']) ? Profile::tryFrom($config['profile']) : null;

        if ($profile === null) {
            throw ConnectMisconfigured::unknownProfile($name, $config['profile']);
        }

        return new Provider(
            name: $name,
            profile: $profile,
            issuer: $config['issuer'],
            clientId: $config['client_id'],
            clientSecret: $config['client_secret'],
            scopes: array_values($config['scopes']),
            caBundle: $config['ca_bundle'] ?: null,
            leeway: (int) $config['leeway'],
            maxTokenAge: (int) $config['max_token_age'],
            cacheTtl: (int) $config['cache_ttl'],
            logoutTokenExp: (bool) $config['logout_token_exp'],
            acrMap: $config['acr'],
            directoryPath: $config['directory']['path'] ?? self::DEFAULTS['directory']['path'],
            directoryCacheTtl: (int) ($config['directory']['cache_ttl'] ?? self::DEFAULTS['directory']['cache_ttl']),
            linksByVerifiedEmail: $config['link_by_verified_email'] === true,
        );
    }

    public function defaultName(): string
    {
        return $this->config->get('lanyard-connect.default', 'default');
    }

    /** The name of the provider whose issuer is exactly this one; null when none is. */
    public function nameOfIssuer(string $issuer): ?string
    {
        if ($issuer === '') {
            return null;
        }

        return array_find($this->names(), fn (string $name): bool => $this->config->get("lanyard-connect.providers.{$name}.issuer") === $issuer);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->config->get('lanyard-connect.providers', [])));
    }
}
