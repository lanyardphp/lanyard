<?php

namespace Lanyard\Console;

use Carbon\CarbonInterval;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;

#[Signature('lanyard:client
    {name : The app\'s name, as people see it (invite emails, connected apps)}
    {--redirect-uri=* : Where sign ins come back to, matched exactly; repeat for more}
    {--post-logout-redirect-uri=* : Where signing out may come back to}
    {--backchannel-logout-uri= : Where back-channel logout tokens are POSTed}
    {--scope=* : The scopes it may be given (default: openid email profile, those of them lanyard.scopes offers); a module\'s only when named}
    {--client-credentials : Let it get tokens of its own (client credentials)}
    {--sector= : A host name shared with the other clients of one product, which then know people by the same subject; fixed once anyone signs in}
    {--id= : A fixed client ID (a UUID), for a reproducible demo; it is updated if it exists}
    {--secret= : A fixed secret of at least 40 letters, digits, ".", "_" or "-" (e.g. openssl rand -hex 32); one is generated if left out}
    {--pkce-optional : Let it sign people in without PKCE, for clients that can\'t send it (the OpenID conformance suite)}
    {--public : A client that can\'t keep a secret, such as a native or browser app: it gets none, always uses PKCE (S256) and gets no tokens of its own}
    {--keep-previous-secret-for= : When the secret changes, how long the old one keeps working too (e.g. "24 hours"); without it, it stops at once}
    {--access= : Who may use it: everyone; assigned (those assigned to it); or exactly these groups, comma-separated (as lanyard:client-settings); left out, a new client admits only those assigned and an existing one keeps its own}
    {--requestable : Let those it doesn\'t admit ask to use it (lanyard:access-requests decides); left out, a new client takes no requests and an existing one keeps its own}
    {--not-requestable : Stop them asking}
    {--min-acr= : The least level anyone signs in to it at, one of the levels this provider declares, or "none" (as lanyard:client-settings); left out, a new client has none of its own and an existing one keeps its own}
    {--claim=* : A claim of its own, released with the profile scope, read from a path on the user model: --claim=department=profile_claims.department (as lanyard:client-settings); left out, a new client has none and an existing one keeps its own}
    {--claim-groups= : The groups its groups claim may name, comma-separated, or "none" (as lanyard:client-settings); left out, a new client\'s claim names the groups assigned to it and an existing one keeps its own}
    {--initiate-login-uri= : Where the launcher sends people to sign in to it, on the origin of one of its redirect URIs, or "none" (as lanyard:client-settings); left out, a new client has none and an existing one keeps its own}
    {--refresh-tokens : Give it a refresh token with each sign in: each works once, rotating, and none outlives the person\'s IdP session}
    {--no-refresh-tokens : Give it none, revoking those it has; left out, it keeps what it has (a new client gets none)}
    {--resource=* : A protected resource it owns (RFC 8707), which agents\' tokens are bound to, or "none" (as lanyard:client-settings); left out, a new client has none and an existing one keeps its own}
    {--third-party : Ask each person to consent before it gets anything (an app another organisation runs); left out, a new client is first party and an existing one keeps its own}
    {--first-party : Sign people in without asking them to consent}')]
#[Description('Register (or update) an OpenID Connect client, first party unless --third-party')]
final class ClientCommand extends Command
{
    use AppliesClientSettings;
    use PrintsStoredText;
    use ReportsRefusals;

    /** The registration's options, by the API's word for each, for ReportsRefusals. */
    private const array REGISTRATION_OPTIONS = ['public' => '--public', 'secret' => '--secret', 'backchannel_logout_uri' => '--backchannel-logout-uri', 'client_credentials' => '--client-credentials', 'pkce_optional' => '--pkce-optional', 'keep_previous_secret_for' => '--keep-previous-secret-for'];

    public function handle(Clients $clients, ClientRegistrations $registrations, Assignments $assignments, AccessRequests $requests, Access $access, ClaimGroups $claimGroups, Resources $resources, DatabaseManager $db, Streams $streams): int
    {
        try {
            $registration = $registrations->make(
                name: $this->argument('name'),
                redirectUris: $this->strings($this->option('redirect-uri')),
                postLogoutRedirectUris: $this->strings($this->option('post-logout-redirect-uri')),
                backchannelLogoutUri: $this->option('backchannel-logout-uri'),
                scopes: $this->strings($this->option('scope')) ?: null,
                clientCredentials: $this->option('client-credentials'),
                sector: $this->option('sector'),
                pkceOptional: $this->option('pkce-optional'),
                id: $this->option('id'),
                secret: $this->option('secret'),
                keepPreviousSecretFor: $this->overlap(),
                public: $this->option('public'),
                resources: $this->givenResources(),
            );

            // One transaction, so a refused setting leaves no client behind.
            [$client, $losing, $streamGone] = $db->transaction(function () use ($clients, $registration, $assignments, $requests, $claimGroups, $streams) {
                // Locked, client first, as register() reads them: a plain read here would fix MySQL's snapshot before its lock.
                Client::query()->whereKey($registration->id)->lockForUpdate()->first();
                $hadStream = Stream::query()->where('client_id', $registration->id)->lockForUpdate()->first(['id']) !== null;
                $client = $clients->register($registration);
                $streamGone = $hadStream && $streams->of($client) === null;
                $this->applyRequestable($requests, $client);
                $this->applyMinimumAcr($clients, $client);
                $this->applyClaims($clients, $client);
                $this->applyClaimGroups($claimGroups, $client);
                $this->applyInitiateLoginUri($clients, $client);
                $this->applyRefreshTokens($clients, $client);
                $this->applyFirstParty($clients, $client);

                return [$client, $this->applyAccess($assignments, $client), $streamGone];
            });
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, [...self::SETTING_OPTIONS, ...self::REGISTRATION_OPTIONS]);
        }

        $this->components->info('Client "'.self::printable($client->name).'" is ready.');
        $this->line("OIDC_CLIENT_ID={$client->id}");

        if ($registration->public) {
            $this->line('It is public: it has no secret, and signs people in with PKCE (S256).');
        } elseif ($this->option('secret') === null) {
            $this->line("OIDC_CLIENT_SECRET={$registration->secret}");
            $this->components->warn('The secret is stored hashed: copy it now.');
        }

        if ($streamGone) {
            $this->components->warn('"'.self::printable($client->name)."\"'s security event stream was removed, and the events still owed on it cancelled: a secret that still worked stopped, or it may no longer have that stream. lanyard:client-settings --ssf-push=<url> or --ssf-poll gives it an operator's.");
        }

        $this->reportMinimumAcr($client);
        $this->reportClaims($client);
        $this->reportClaimGroups($claimGroups, $client);
        $this->reportInitiateLoginUri($client);
        $this->reportRefreshTokens($client);
        $this->reportResources($resources, $client);
        $this->reportFirstParty($client);
        $this->reportAccess($access, $client, $losing);

        return self::SUCCESS;
    }

    /** @throws ValidationException when it isn't a length of time */
    private function overlap(): ?CarbonInterval
    {
        $given = $this->option('keep-previous-secret-for');

        if ($given === null) {
            return null;
        }

        try {
            return CarbonInterval::make((string) $given) ?? throw new InvalidArgumentException;
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['keep_previous_secret_for' => "--keep-previous-secret-for takes a length of time, such as \"24 hours\", not \"{$given}\"."]);
        }
    }

    /**
     * A repeatable option's values. One given without a value is null here,
     * and becomes an empty string, which the registration refuses.
     *
     * @param  array<int, string|null>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_map(strval(...), array_values($values));
    }
}
