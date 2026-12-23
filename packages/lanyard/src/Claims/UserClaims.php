<?php

namespace Lanyard\Claims;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Lanyard\Access\ClaimGroups;
use Lanyard\Consent\Consents;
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
 * (ClaimGroups). Only a claim a scope lists is ever released, and only
 * while the client is registered for that scope (a third party's, while it
 * is also granted), checked at every release: a resolver's value under any
 * other name (sub, acr, phone_number...) never goes out.
 *
 * @internal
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
     * The claims no scope lists that a claims request may still name: sub
     * and acr, for ClaimsRequest::acceptsSubject() and essentialAcrValues().
     * Lanyard sets them itself; release() never takes them.
     */
    private const array CHECKED_BY_REQUEST = ['sub', 'acr'];

    /**
     * Whether a claims request may name the claim, with these scopes: one of
     * them asks for it, or it's sub or acr (CHECKED_BY_REQUEST). Any other
     * name is dropped before the request is stored.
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

        return in_array($claim, self::CHECKED_BY_REQUEST, true);
    }

    /**
     * The scopes whose claims the client may have: those it's registered
     * for now; a third party's only those of them asked for or granted,
     * which its consent covers (Consents): the consent page lists scopes.
     *
     * @param  list<string>  $scopes  those asked for, or granted
     * @return list<string>
     */
    public static function scopesFor(Client $client, array $scopes): array
    {
        return Consents::isThirdParty($client) ? array_values(array_intersect($scopes, $client->scopes)) : $client->scopes;
    }

    /**
     * The claims each scope asks for, the client's mapped claims among
     * profile's (those MappedClaims may map: never a protocol or standard
     * claim's name).
     *
     * @return array<string, list<string>>
     */
    private static function byScope(Client $client): array
    {
        return [...self::BY_SCOPE, 'profile' => [...self::BY_SCOPE['profile'], ...self::mapped($client)]];
    }

    /**
     * The names of the client's mapped claims MappedClaims may map: never a
     * protocol or standard claim's.
     *
     * @return list<string>
     */
    private static function mapped(Client $client): array
    {
        return array_values(array_filter(array_map('strval', array_keys($client->claim_map ?? [])), MappedClaims::mayMap(...)));
    }

    /**
     * Those of the names a scope lists that the client may have now
     * (scopesFor(), against its registration as it is, not as it was when
     * the claims request was stored), with the person's values. A mapped
     * claim's value comes only from its path (MappedClaims), never from the
     * resolver, even when the path gives nothing.
     *
     * @param  list<string>  $scopes  the granted ones
     * @param  array<string>  $names
     * @param  array<string, array<string, mixed>>  $requested
     * @return array<non-empty-string, mixed>
     */
    private function release(Authenticatable $user, Client $client, array $scopes, array $names, array $requested): array
    {
        $names = array_values(array_intersect($names, Arr::flatten(Arr::only(self::byScope($client), self::scopesFor($client, $scopes)))));

        $claims = [
            ...Arr::except($this->resolver->claims($user, $client, $scopes), self::mapped($client)),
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
