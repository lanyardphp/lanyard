<?php

namespace Lanyard\Console;

use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;

/**
 * The settings lanyard:client-settings changes and lanyard:client takes too,
 * read from their options for Clients::applySettings(), each only when it's
 * given, so one left out keeps what's stored.
 *
 * @internal
 */
trait AppliesClientSettings
{
    use PrintsStoredText;
    use WarnsWithoutBackChannel;

    /** Each setting's option, by the API's word for what it names, for ReportsRefusals. */
    private const array SETTING_OPTIONS = ['groups' => '--access', 'min_acr' => '--min-acr', 'claims' => '--claim', 'claim_groups' => '--claim-groups', 'initiate_login_uri' => '--initiate-login-uri', 'resources' => '--resource'];

    /**
     * The settings given: --access (everyone; assigned, keeping whoever is
     * assigned; or exactly these groups, keeping the people assigned and the
     * groups that stay), --requestable or --not-requestable, --min-acr
     * ("none" for none of its own), --claim (an empty path unmaps it),
     * --claim-groups ("none" for those assigned to it), --initiate-login-uri
     * ("none" for nowhere), --refresh-tokens or --no-refresh-tokens, and
     * --third-party or --first-party. Not the resources: lanyard:client
     * registers those.
     *
     * @return array{access?: ClientAccess|list<string>, requestable?: bool, min_acr?: string|null, claims?: array<string, string|null>, claim_groups?: list<string>, initiate_login_uri?: string|null, refresh_tokens?: bool, first_party?: bool}
     *
     * @throws ValidationException when an option is malformed, or given with its opposite
     */
    private function givenSettings(): array
    {
        $settings = [];
        $access = $this->option('access');

        if ($access !== null) {
            $settings['access'] = ClientAccess::tryFrom($access) ?? self::names($access);

            if ($settings['access'] === []) {
                throw ValidationException::withMessages(['--access' => '--access takes "everyone", "assigned" or the groups who may use the client, comma-separated (--access=staff,ops).']);
            }
        }

        if (($requestable = $this->eitherOf('requestable', 'not-requestable')) !== null) {
            $settings['requestable'] = $requestable;
        }

        if (($minAcr = $this->option('min-acr')) !== null) {
            $settings['min_acr'] = $minAcr === 'none' ? null : $minAcr;
        }

        if (($claims = $this->givenClaims()) !== []) {
            $settings['claims'] = $claims;
        }

        if (($claimGroups = $this->option('claim-groups')) !== null) {
            $groups = self::names($claimGroups);

            if ($groups === []) {
                throw ValidationException::withMessages(['--claim-groups' => '--claim-groups takes the groups the client\'s groups claim may name, comma-separated (--claim-groups=staff,ops), or "none" for those assigned to it.']);
            }

            $settings['claim_groups'] = $groups === ['none'] ? [] : $groups;
        }

        if (($uri = $this->option('initiate-login-uri')) !== null) {
            $settings['initiate_login_uri'] = $uri === 'none' ? null : $uri;
        }

        if (($refreshTokens = $this->eitherOf('refresh-tokens', 'no-refresh-tokens')) !== null) {
            $settings['refresh_tokens'] = $refreshTokens;
        }

        if (($thirdParty = $this->eitherOf('third-party', 'first-party')) !== null) {
            $settings['first_party'] = ! $thirdParty;
        }

        return $settings;
    }

    /**
     * true for --$yes, false for --$no, null for neither.
     *
     * @throws ValidationException when both are given
     */
    private function eitherOf(string $yes, string $no): ?bool
    {
        $yesGiven = (bool) $this->option($yes);
        $noGiven = (bool) $this->option($no);

        if ($yesGiven && $noGiven) {
            throw ValidationException::withMessages(["--{$yes}" => "Give --{$yes} or --{$no}, not both."]);
        }

        return $yesGiven || $noGiven ? $yesGiven : null;
    }

    /**
     * --claim=<name>=<path>, repeatable: a claim of the client's own, read
     * from that path on the host's user model; an empty path unmaps it.
     *
     * @return array<string, string|null>
     *
     * @throws ValidationException
     */
    private function givenClaims(): array
    {
        $paths = [];

        foreach ($this->option('claim') as $given) {
            if (! str_contains((string) $given, '=')) {
                throw ValidationException::withMessages(['--claim' => '--claim takes a claim\'s name and its path on the user model, as --claim=department=profile_claims.department, or an empty path to unmap it (--claim=department=).']);
            }

            [$name, $path] = explode('=', (string) $given, 2);
            $paths[$name] = $path === '' ? null : $path;
        }

        return $paths;
    }

    /** @return list<string> the names in a comma-separated list, blanks left out */
    private static function names(string $given): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $given)), fn (string $name) => $name !== ''));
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
