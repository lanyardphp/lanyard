<?php

namespace Lanyard\Console;

use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;

/**
 * The settings lanyard:client-settings changes and lanyard:client takes too,
 * each applied through the governance API only when it's given, so one left
 * out keeps what's stored.
 */
trait AppliesClientSettings
{
    use PrintsStoredText;
    use WarnsWithoutBackChannel;

    /** Each setting's option, by the API's word for what it names, for ReportsRefusals. */
    private const array SETTING_OPTIONS = ['groups' => '--access', 'min_acr' => '--min-acr', 'claims' => '--claim', 'claim_groups' => '--claim-groups', 'initiate_login_uri' => '--initiate-login-uri', 'resources' => '--resource'];

    /**
     * --access: everyone; assigned, keeping whoever is assigned; or exactly
     * these groups, keeping the people assigned and the groups that stay.
     *
     * @return list<string> the people signed in to the client who lose access, each signed out of it; none when --access is left out
     *
     * @throws ValidationException
     */
    private function applyAccess(Assignments $assignments, Client $client): array
    {
        $given = $this->option('access');

        if ($given === null) {
            return [];
        }

        $access = ClientAccess::tryFrom($given);

        if ($access !== null) {
            return $assignments->setAccess($client, $access, null);
        }

        $groups = array_values(array_filter(array_map(trim(...), explode(',', $given)), fn (string $group) => $group !== ''));

        if ($groups === []) {
            throw ValidationException::withMessages(['--access' => '--access takes "everyone", "assigned" or the groups who may use the client, comma-separated (--access=staff,ops).']);
        }

        return $assignments->replaceGroups($client, $groups, null);
    }

    /**
     * --requestable or --not-requestable: whether people the client doesn't
     * admit may ask to use it.
     *
     * @throws ValidationException when both are given
     */
    private function applyRequestable(AccessRequests $requests, Client $client): void
    {
        $requestable = (bool) $this->option('requestable');
        $notRequestable = (bool) $this->option('not-requestable');

        if ($requestable && $notRequestable) {
            throw ValidationException::withMessages(['--requestable' => 'Give --requestable or --not-requestable, not both.']);
        }

        if (! $requestable && ! $notRequestable) {
            return;
        }

        $requests->setRequestable($client, $requestable, null);
    }

    /**
     * --min-acr: the least level anyone signs in to the client at, or none
     * of its own.
     *
     * @throws ValidationException when the host doesn't declare the level
     */
    private function applyMinimumAcr(Clients $clients, Client $client): void
    {
        $given = $this->option('min-acr');

        if ($given === null) {
            return;
        }

        $clients->setMinimumAcr($client, $given === 'none' ? null : $given, null);
    }

    /**
     * --claim=<name>=<path>, repeatable: a claim of the client's own, read
     * from that path on the host's user model; an empty path unmaps it.
     *
     * @throws ValidationException
     */
    private function applyClaims(Clients $clients, Client $client): void
    {
        $paths = [];

        foreach ($this->option('claim') as $given) {
            if (! str_contains((string) $given, '=')) {
                throw ValidationException::withMessages(['--claim' => '--claim takes a claim\'s name and its path on the user model, as --claim=department=profile_claims.department, or an empty path to unmap it (--claim=department=).']);
            }

            [$name, $path] = explode('=', (string) $given, 2);
            $paths[$name] = $path === '' ? null : $path;
        }

        if ($paths !== []) {
            $clients->mapClaims($client, $paths, null);
        }
    }

    /**
     * --claim-groups: exactly the groups the client's groups claim may name,
     * or none of its own, so it names those assigned to it.
     *
     * @throws ValidationException
     */
    private function applyClaimGroups(ClaimGroups $claimGroups, Client $client): void
    {
        $given = $this->option('claim-groups');

        if ($given === null) {
            return;
        }

        $groups = array_values(array_filter(array_map(trim(...), explode(',', $given)), fn (string $group) => $group !== ''));

        if ($groups === []) {
            throw ValidationException::withMessages(['--claim-groups' => '--claim-groups takes the groups the client\'s groups claim may name, comma-separated (--claim-groups=staff,ops), or "none" for those assigned to it.']);
        }

        $claimGroups->set($client, $groups === ['none'] ? [] : $groups, null);
    }

    /** Which groups the client's groups claim may name once --claim-groups changed them, and that it gets none without the groups scope. */
    private function reportClaimGroups(ClaimGroups $claimGroups, Client $client): void
    {
        if ($this->option('claim-groups') === null) {
            return;
        }

        $app = self::printable($client->name);
        $named = $claimGroups->of($client)->pluck('name')->all();

        $this->line($named === []
            ? "With the groups scope, \"{$app}\" learns which of the groups assigned to it each person is in."
            : "With the groups scope, \"{$app}\" learns which of ".implode(', ', $named).' each person is in.');

        if (! $client->hasScope('groups')) {
            $this->components->warn("\"{$app}\" isn't registered for the groups scope, so it gets no groups claim (lanyard:client --scope).");
        }
    }

    /** The claims the client maps once a --claim changed them, by name, and that it gets none without the profile scope. */
    private function reportClaims(Client $client): void
    {
        if ($this->option('claim') === []) {
            return;
        }

        $app = self::printable($client->name);
        $map = $client->claim_map ?? [];
        ksort($map);

        if ($map === []) {
            $this->line("\"{$app}\" maps no claims of its own.");

            return;
        }

        $this->line("With the profile scope, \"{$app}\" gets ".implode(', ', array_map(fn (string $name, string $path) => "{$name} ({$path})", array_keys($map), $map)).'.');

        if (! $client->hasScope('profile')) {
            $this->components->warn("\"{$app}\" isn't registered for the profile scope, so it gets none of them (lanyard:client --scope).");
        }
    }

    /**
     * --initiate-login-uri: where the launcher sends someone to sign in to
     * the client, or none, so it doesn't link to it.
     *
     * @throws ValidationException when the URI doesn't hold up
     */
    private function applyInitiateLoginUri(Clients $clients, Client $client): void
    {
        $given = $this->option('initiate-login-uri');

        if ($given === null) {
            return;
        }

        $clients->setInitiateLoginUri($client, $given === 'none' ? null : $given);
    }

    /** Where a given --initiate-login-uri sends people from the launcher. */
    private function reportInitiateLoginUri(Client $client): void
    {
        if ($this->option('initiate-login-uri') === null) {
            return;
        }

        $app = self::printable($client->name);
        $this->line($client->initiate_login_uri === null
            ? "The launcher doesn't link to \"{$app}\"."
            : "The launcher signs those who may use \"{$app}\" in at {$client->initiate_login_uri}.");
    }

    /**
     * --resource=<uri>, repeatable: exactly the protected resources the
     * client owns, or "none" for none.
     *
     * @throws ValidationException
     */
    private function applyResources(Resources $resources, Client $client): void
    {
        $given = $this->givenResources();

        if ($given !== null) {
            $resources->set($client, $given);
        }
    }

    /** @return list<string>|null what --resource asks for: none for "none", null when it's left out */
    private function givenResources(): ?array
    {
        $given = $this->option('resource');

        if ($given === []) {
            return null;
        }

        return $given === ['none'] ? [] : array_map(strval(...), array_values($given));
    }

    /** Which resources the client owns once --resource changed them. */
    private function reportResources(Resources $resources, Client $client): void
    {
        if ($this->option('resource') === []) {
            return;
        }

        $app = self::printable($client->name);
        $owned = $resources->of($client);

        $this->line($owned === []
            ? "\"{$app}\" owns no resources."
            : 'Agents may ask for tokens bound to '.implode(', ', $owned)." (scope mcp:use); only \"{$app}\" gets to know who each is for.");
    }

    /**
     * --third-party or --first-party: whether people are asked to consent
     * before the client gets anything (Lanyard\Consent\Consents).
     *
     * @throws ValidationException when both are given
     */
    private function applyFirstParty(Clients $clients, Client $client): void
    {
        $thirdParty = (bool) $this->option('third-party');
        $firstParty = (bool) $this->option('first-party');

        if ($thirdParty && $firstParty) {
            throw ValidationException::withMessages(['--third-party' => 'Give --third-party or --first-party, not both.']);
        }

        if ($thirdParty || $firstParty) {
            $clients->setFirstParty($client, $firstParty);
        }
    }

    /** What a given --third-party or --first-party means for the people signing in. */
    private function reportFirstParty(Client $client): void
    {
        if (! $this->option('third-party') && ! $this->option('first-party')) {
            return;
        }

        $app = self::printable($client->name);
        $this->line($client->first_party
            ? "\"{$app}\" is first party: nobody is asked to consent, unless it asks (prompt=consent) or runs on their device (a public client with a loopback redirect)."
            : "\"{$app}\" is third party: each person is asked to consent before it gets anything, and again for anything more.");
    }

    /** What a given --min-acr set, and from when it applies. */
    private function reportMinimumAcr(Client $client): void
    {
        if ($this->option('min-acr') === null) {
            return;
        }

        $app = self::printable($client->name);
        $this->line($client->min_acr === null
            ? "\"{$app}\" has no minimum level of its own."
            : "Signing in to \"{$app}\" takes at least {$client->min_acr}, from each person's next sign in.");
    }

    /**
     * --refresh-tokens or --no-refresh-tokens: whether the client gets a
     * refresh token with each sign in (Clients::setRefreshTokens()).
     *
     * @throws ValidationException when both are given
     */
    private function applyRefreshTokens(Clients $clients, Client $client): void
    {
        $on = (bool) $this->option('refresh-tokens');
        $off = (bool) $this->option('no-refresh-tokens');

        if ($on && $off) {
            throw ValidationException::withMessages(['--refresh-tokens' => 'Give --refresh-tokens or --no-refresh-tokens, not both.']);
        }

        if ($on || $off) {
            $clients->setRefreshTokens($client, $on);
        }
    }

    /** What a given --refresh-tokens or --no-refresh-tokens set. */
    private function reportRefreshTokens(Client $client): void
    {
        $app = self::printable($client->name);

        if ($this->option('refresh-tokens')) {
            $this->line("\"{$app}\" gets a refresh token with each sign in: each works once, and none outlives the person's session.");
        } elseif ($this->option('no-refresh-tokens')) {
            $this->line("\"{$app}\" gets no refresh tokens, and those it had are revoked.");
        }
    }

    /**
     * How many a changed --access signed out of a client that existed
     * before; whether those it doesn't admit may ask to use it; and what
     * the client's access leaves out.
     *
     * @param  list<string>  $losing
     */
    private function reportAccess(Access $access, Client $client, array $losing): void
    {
        $app = self::printable($client->name);

        if ($this->option('access') !== null && ! $client->wasRecentlyCreated) {
            $this->line(match (count($losing)) {
                0 => "Nobody who has signed in to \"{$app}\" loses access.",
                1 => "1 person who has signed in to \"{$app}\" loses access.",
                default => count($losing)." people who have signed in to \"{$app}\" lose access.",
            });
        }

        if ($client->access === ClientAccess::Everyone) {
            return;
        }

        if ($client->requestable) {
            $this->line("Those it doesn't admit may ask to use \"{$app}\" (lanyard:access-requests list).");
        } elseif ($this->option('not-requestable')) {
            $this->line("Nobody may ask to use \"{$app}\".");
        }

        if (! $access->anyoneMayUse($client)) {
            $this->components->warn("Nobody can sign in to \"{$app}\" yet: assign a group or a person to it (lanyard:assign), or open it to everyone (--access=everyone).");
        }

        $this->warnIfOnlyTokensCanBeRevoked($client);
    }
}
