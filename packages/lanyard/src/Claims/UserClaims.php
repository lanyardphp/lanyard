<?php

namespace Lanyard\Claims;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Lanyard\Access\ClaimGroups;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Models\Client;

/**
 * Which of a person's claims (OIDC Core 5.1) a client gets: those its
 * granted scopes ask for (5.4), from userinfo, and those asked for by name
 * (5.5), each left out when the person has no value for it or not the value
 * asked for. A claim nobody has a value for is left out, never sent empty
 * (5.3.2). The values come from the host's ClaimsResolver, those of the
 * claims the client maps (MappedClaims), which count as profile's, and the
 * groups claim, the groups scope's: the person's groups the client may see
 * (ClaimGroups).
 */
final readonly class UserClaims
{
    public const array BY_SCOPE = [
        'email' => ['email', 'email_verified'],
        'profile' => ['name', 'family_name', 'given_name', 'middle_name', 'nickname', 'preferred_username', 'profile',
            'picture', 'website', 'gender', 'birthdate', 'zoneinfo', 'locale', 'updated_at'],
        'groups' => ['groups'],
    ];

    public function __construct(private ClaimsResolver $resolver, private MappedClaims $mappedClaims, private ClaimGroups $claimGroups) {}

    /**
     * Userinfo's claims: those the scopes ask for, and those asked for by name.
     *
     * @param  list<string>  $scopes  the granted ones
     * @param  array<string, array<string, mixed>>  $requested  claim name => its request (ClaimsRequest::in())
     * @return array<non-empty-string, mixed>
     */
    public function forUserinfo(Authenticatable $user, Client $client, array $scopes, array $requested): array
    {
        return $this->release($user, $client, $scopes, [...Arr::flatten(Arr::only(self::byScope($client), $scopes)), ...array_keys($requested)], $requested);
    }

    /**
     * The ID token's claims: only those asked for by name; the scopes' come
     * from userinfo (5.4).
     *
     * @param  list<string>  $scopes  the granted ones
     * @param  array<string, array<string, mixed>>  $requested
     * @return array<non-empty-string, mixed>
     */
    public function forIdToken(Authenticatable $user, Client $client, array $scopes, array $requested): array
    {
        return $this->release($user, $client, $scopes, array_keys($requested), $requested);
    }

    /**
     * Whether the client, with these scopes, may have the claim: one of its
     * scopes asks for it, or no scope does (sub, acr, auth_time...).
     *
     * @param  list<string>  $scopes
     */
    public static function mayGoTo(string $claim, Client $client, array $scopes): bool
    {
        foreach (self::byScope($client) as $scope => $claims) {
            if (in_array($claim, $claims, true)) {
                return in_array($scope, $scopes, true);
            }
        }

        return true;
    }

    /**
     * The claims each scope asks for, the client's mapped claims among
     * profile's.
     *
     * @return array<string, list<string>>
     */
    private static function byScope(Client $client): array
    {
        return [...self::BY_SCOPE, 'profile' => [...self::BY_SCOPE['profile'], ...array_keys($client->claim_map ?? [])]];
    }

    /**
     * @param  list<string>  $scopes
     * @param  array<string>  $names
     * @param  array<string, array<string, mixed>>  $requested
     * @return array<non-empty-string, mixed>
     */
    private function release(Authenticatable $user, Client $client, array $scopes, array $names, array $requested): array
    {
        $claims = [
            ...$this->resolver->claims($user, $client, $scopes),
            ...$this->mappedClaims->of($user, Arr::only($client->claim_map ?? [], $names)),
            ...$this->groups($user, $client, $names),
        ];

        return array_filter(
            Arr::only($claims, $names),
            fn (mixed $value, string $claim) => ! in_array($value, [null, '', []], true) && ClaimsRequest::matches($value, $requested[$claim] ?? []),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The groups claim, when it's asked for: replacing a resolver's, so it
     * never names a group the client may not see.
     *
     * @param  array<string>  $names
     * @return array{groups?: list<string>}
     */
    private function groups(Authenticatable $user, Client $client, array $names): array
    {
        if (! in_array('groups', $names, true)) {
            return [];
        }

        return ['groups' => $this->claimGroups->claimFor((string) $user->getAuthIdentifier(), $client)];
    }
}
