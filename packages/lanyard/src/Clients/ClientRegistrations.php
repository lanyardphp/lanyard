<?php

namespace Lanyard\Clients;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Assurance\DeclaredLevel;
use Lanyard\Claims\MappedClaims;
use Lanyard\Contracts\Assurance;
use Lanyard\Scopes;
use Lanyard\Security\HostResolver;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\HttpsUrl;
use Lanyard\Security\PublicUrl;
use SensitiveParameter;
use Time\Duration;

/** Relying parties as an admin asks to register them (lanyard:client, a seeder, a setup script), checked. */
final readonly class ClientRegistrations
{
    /** Why an initiate login URI is refused, whichever part of the rule it breaks. */
    private const string INITIATE_LOGIN_URI_RULE = 'The initiate login URI (initiate_login_uri) is a URL of up to 255 characters on the origin of one of the client\'s redirect URIs, https outside local and testing, without a user name, password or fragment.';

    /** Why a resource is refused, whichever part of the rule it breaks. */
    private const string RESOURCE_RULE = 'A resource (resources) is an https URL of up to 255 characters without a user name, password or fragment, matched exactly: ":input" isn\'t one.';

    /**
     * A host name, as OpenID Connect's sector identifier is (Core 8.1). It
     * always has a dot, so it can't be mistaken for a client ID (a UUID),
     * which is the sector of a client without one.
     */
    private const string SECTOR_FORMAT = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @internal the container builds it */
    public function __construct(
        private Factory $validation,
        private Scopes $scopes,
        private Repository $config,
        private HttpsRequirement $https,
        private HostResolver $resolver,
        private Assurance $assurance,
        private MappedClaims $mappedClaims,
    ) {}

    /**
     * @param  list<string>  $redirectUris  where sign ins come back to, matched exactly
     * @param  list<string>  $postLogoutRedirectUris  where signing out may come back to
     * @param  string|null  $backchannelLogoutUri  where back-channel logout tokens are POSTed
     * @param  list<string>|null  $scopes  from lanyard.scopes (and any a module adds); a module's only when asked for; none: those of DEFAULT_SCOPES the host offers
     * @param  bool  $clientCredentials  tokens of its own, which the directory API takes
     * @param  string|null  $sector  shared with the other clients of one product, which then know people by the same subject; none: a sector of its own
     * @param  bool  $pkceOptional  signing people in without PKCE, for confidential clients that can't send it (the OpenID conformance suite)
     * @param  string|null  $id  a fixed ID (a UUID); the client with it is updated
     * @param  string|null  $secret  at least 40 letters, digits, ".", "_" or "-"; a new one is made when left out
     * @param  CarbonInterval|null  $keepPreviousSecretFor  how long the secret this one replaces keeps working next to it, up to lanyard.previous_secret_max_hours; none: it stops at once
     * @param  ClientAccess|null  $access  who may use it; none: a registered client keeps its own, and a new one admits only those assigned to it
     * @param  bool|null  $requestable  whether someone it doesn't admit may ask to use it; none: a registered client keeps its own, and a new one isn't
     * @param  string|null  $minAcr  the least level anyone signs in to it at, one of the host's (Assurance::levels()); none: a registered client keeps its own, and a new one has none
     * @param  array<string, string>|null  $claimMap  claims of its own, released with profile: claim name => path on the host's user model (MappedClaims); none: a registered client keeps its own, and a new one has none
     * @param  string|null  $initiateLoginUri  where the launcher sends someone to sign in to it (OIDC Core 4), on the origin of one of its redirect URIs; none: a registered client keeps its own, and a new one has none
     * @param  bool  $public  a client that can't keep a secret (a native or browser app): it gets none, always uses PKCE (S256) and gets no tokens of its own, so it can't take a secret, clientCredentials, pkceOptional, keepPreviousSecretFor or resources
     * @param  list<string>|null  $resources  the protected resources it owns (RFC 8707), each an https URL without a fragment, matched exactly; a confidential client's only; none: a registered client keeps its own, and a new one has none
     *
     * @throws ValidationException
     */
    public function make(
        string $name,
        array $redirectUris,
        array $postLogoutRedirectUris = [],
        ?string $backchannelLogoutUri = null,
        ?array $scopes = null,
        bool $clientCredentials = false,
        ?string $sector = null,
        bool $pkceOptional = false,
        ?string $id = null,
        #[SensitiveParameter] ?string $secret = null,
        ?CarbonInterval $keepPreviousSecretFor = null,
        ?ClientAccess $access = null,
        ?bool $requestable = null,
        ?string $minAcr = null,
        ?array $claimMap = null,
        ?string $initiateLoginUri = null,
        bool $public = false,
        ?array $resources = null,
    ): ClientRegistration {
        return $this->check(new ClientRegistration(
            name: $name,
            redirectUris: $redirectUris,
            postLogoutRedirectUris: $postLogoutRedirectUris,
            backchannelLogoutUri: $backchannelLogoutUri,
            scopes: $scopes ?? array_values(array_intersect(ClientRegistration::DEFAULT_SCOPES, $this->scopes->names())),
            clientCredentials: $clientCredentials,
            sector: $sector,
            pkceOptional: $pkceOptional,
            id: $id ?? (string) Str::uuid7(),
            // A public client is given no secret, and one asked for is kept for check() to refuse.
            secret: $public ? $secret : ($secret ?? Str::random(48)),
            keepPreviousSecretFor: $keepPreviousSecretFor,
            access: $access,
            requestable: $requestable,
            minAcr: $minAcr,
            claimMap: $claimMap,
            initiateLoginUri: $initiateLoginUri,
            public: $public,
            resources: $resources,
        ));
    }

    /**
     * The registration, once it holds up, however it was built: make() and
     * Clients::register() both check it, so none that doesn't is stored.
     *
     * @throws ValidationException
     */
    public function check(ClientRegistration $registration): ClientRegistration
    {
        $public = $registration->public;
        $offered = $this->scopes->names();
        [$overlapRule, $overlapMessage] = $this->previousSecretWindowRule();
        $httpsRequired = $this->https->applies();

        $redirect = self::redirectUriRules($httpsRequired);

        // Left out when null, so "filled" refuses an empty string and nothing else.
        $this->validation->make(array_filter([
            'name' => $registration->name,
            'redirect_uris' => $registration->redirectUris,
            'post_logout_redirect_uris' => $registration->postLogoutRedirectUris,
            'backchannel_logout_uri' => $registration->backchannelLogoutUri,
            'scopes' => $registration->scopes,
            'client_credentials' => $registration->clientCredentials,
            'sector' => $registration->sector,
            'pkce_optional' => $registration->pkceOptional,
            'id' => $registration->id,
            'secret' => $registration->secret,
            'keep_previous_secret_for' => $registration->keepPreviousSecretFor === null ? null : (int) $registration->keepPreviousSecretFor->totalSeconds,
            'min_acr' => $registration->minAcr,
            'initiate_login_uri' => $registration->initiateLoginUri,
            'resources' => $registration->resources,
        ], fn (mixed $value) => $value !== null), [
            'name' => ['required', 'string', 'max:100'],
            'redirect_uris' => ['required', 'array', 'list'],
            'redirect_uris.*' => ['required', ...$redirect],
            'post_logout_redirect_uris' => ['array', 'list'],
            'post_logout_redirect_uris.*' => ['required', ...$redirect],
            'backchannel_logout_uri' => $this->endpointRules(),
            'scopes' => ['required', 'array', 'list'],
            'scopes.*' => ['required', 'string', Rule::in($offered)],
            'client_credentials' => $public ? ['declined'] : [],
            'sector' => ['filled', 'regex:'.self::SECTOR_FORMAT],
            'pkce_optional' => $public ? ['declined'] : [],
            'id' => ['filled', 'uuid'],
            'secret' => $public ? ['missing'] : ['required', 'string', 'min:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'keep_previous_secret_for' => $public ? ['missing'] : $overlapRule,
            'min_acr' => [new DeclaredLevel($this->assurance)],
            'initiate_login_uri' => $this->initiateLoginUriRules($registration->redirectUris),
            'resources' => $public ? ['array', 'list', 'max:0'] : ['array', 'list'],
            'resources.*' => self::resourceRules(),
        ], [
            // A client sends it form-encoded in HTTP Basic (RFC 6749 2.3.1),
            // which league never decodes: every form encoder leaves these as
            // they are, so a client that encodes and one that doesn't agree.
            'secret.regex' => 'The secret may only hold letters, digits, ".", "_" and "-".',
            'secret.missing' => 'A public client (public) has no secret (secret).',
            'keep_previous_secret_for.missing' => 'A public client (public) has no previous secret to keep (keep_previous_secret_for).',
            // Nothing proves a public client is who it says, so it gets no
            // token of its own, and only PKCE stops someone else redeeming
            // a code it was given.
            'client_credentials.declined' => 'A public client (public) can\'t get tokens of its own (client_credentials).',
            'pkce_optional.declined' => 'A public client (public) can\'t be let off PKCE (pkce_optional).',
            // Introspection, which tells a resource's client who a token is
            // for, takes a confidential client (IntrospectionController).
            'resources.max' => 'A public client (public) can\'t own a resource (resources): only a confidential client can ask who a token is for.',
            'keep_previous_secret_for' => $overlapMessage,
            'initiate_login_uri' => self::INITIATE_LOGIN_URI_RULE,
            'resources.*' => self::RESOURCE_RULE,
        ], [
            'backchannel_logout_uri' => 'back-channel logout URI (backchannel_logout_uri)',
        ])->validate();

        $this->mappedClaims->check($registration->claimMap ?? []);

        return $registration;
    }

    /**
     * How long a replaced secret keeps working next to the new one
     * (Clients::rotateSecret()), held to the rule a registration's
     * keepPreviousSecretFor is; null for not at all.
     *
     * @throws ValidationException when it's under a second or past lanyard.previous_secret_max_hours
     */
    public function checkPreviousSecretWindow(?CarbonInterval $keepFor): void
    {
        if ($keepFor === null) {
            return;
        }

        [$rule, $message] = $this->previousSecretWindowRule();

        $this->validation->make(
            ['keep_previous_secret_for' => (int) $keepFor->totalSeconds],
            ['keep_previous_secret_for' => $rule],
            ['keep_previous_secret_for' => $message],
        )->validate();
    }

    /** @return array{list<string>, string} the rule for how long a replaced secret keeps working, in seconds, and why one is refused */
    private function previousSecretWindowRule(): array
    {
        $maxHours = (int) $this->config->get('lanyard.previous_secret_max_hours');

        return [
            ['integer', 'min:1', 'max:'.Duration::fromHours($maxHours)->seconds],
            "The previous secret can keep working for between a second and {$maxHours} hours (lanyard.previous_secret_max_hours).",
        ];
    }

    /**
     * Where the browser is sent back to, an operator's client's or a
     * metadata document's (MetadataDocuments): http or https without a
     * user name, password or fragment, and https outside local and testing
     * but for the loopback IP literals a native app listens on (HttpsUrl).
     *
     * @param  bool  $httpsRequired  whether https is required here (HttpsRequirement)
     * @return list<mixed>
     */
    public static function redirectUriRules(bool $httpsRequired): array
    {
        return ['url:http,https', 'not_regex:/#/', self::parsesWithoutCredentials(...), new HttpsUrl($httpsRequired, loopbackAllowed: true)];
    }

    /**
     * A client's minimum level, set on its own (Clients::setMinimumAcr()),
     * held to the rule a registration's is.
     *
     * @throws ValidationException when the host doesn't declare it
     */
    public function checkMinimumAcr(string $acr): void
    {
        $this->validation->make(['min_acr' => $acr], ['min_acr' => [new DeclaredLevel($this->assurance)]])->validate();
    }

    /**
     * A client's initiate login URI, set on its own
     * (Clients::setInitiateLoginUri()), held to the rule a registration's is
     * against the client's redirect URIs.
     *
     * @param  list<string>  $redirectUris
     *
     * @throws ValidationException
     */
    public function checkInitiateLoginUri(string $uri, array $redirectUris): void
    {
        $this->validation->make(
            ['initiate_login_uri' => $uri],
            ['initiate_login_uri' => $this->initiateLoginUriRules($redirectUris)],
            ['initiate_login_uri' => self::INITIATE_LOGIN_URI_RULE],
        )->validate();
    }

    /**
     * An SSF stream's push endpoint, held to a back-channel logout URI's
     * rule.
     *
     * @throws ValidationException
     */
    public function checkEndpointUrl(string $url): void
    {
        $this->validation->make(
            ['endpoint_url' => $url],
            ['endpoint_url' => ['bail', ...$this->endpointRules()]],
            attributes: ['endpoint_url' => 'push endpoint (endpoint_url)'],
        )->validate();
    }

    /**
     * Where the IdP sends requests by itself: at most the 255 characters
     * its column holds, no credentials or fragment, https and a public
     * address outside local and testing.
     *
     * @return list<mixed>
     */
    private function endpointRules(): array
    {
        $httpsRequired = $this->https->applies();

        return ['filled', 'max:255', 'url:http,https', 'not_regex:/#/', self::parsesWithoutCredentials(...), new HttpsUrl($httpsRequired), new PublicUrl($httpsRequired, $this->resolver)];
    }

    /**
     * A client's resources, set on their own (Resources::set()), held to
     * the rule a registration's are.
     *
     * @param  list<string>  $resources
     *
     * @throws ValidationException
     */
    public function checkResources(array $resources): void
    {
        foreach ($resources as $resource) {
            $this->validation->make(['resources' => $resource], ['resources' => self::resourceRules()], ['resources' => self::RESOURCE_RULE])->validate();
        }
    }

    /**
     * Whether the URL is on the origin (scheme, host and port) of one of the
     * redirect URIs: the launcher links people only to the client's own
     * site, and stops when its redirect URIs move elsewhere (Launcher).
     *
     * @param  list<string>  $redirectUris
     */
    public static function isOnTheOriginOfOneOf(string $url, array $redirectUris): bool
    {
        $origin = self::origin($url);

        return $origin !== null && in_array($origin, array_map(self::origin(...), $redirectUris), true);
    }

    /**
     * @param  list<string>  $redirectUris
     * @return list<mixed>
     */
    private function initiateLoginUriRules(array $redirectUris): array
    {
        return ['bail', 'filled', 'max:255', 'url:http,https', 'not_regex:/#/', self::parsesWithoutCredentials(...), new HttpsUrl($this->https->applies()),
            function (string $attribute, string $value, Closure $fail) use ($redirectUris) {
                if (! self::isOnTheOriginOfOneOf($value, $redirectUris)) {
                    $fail(self::INITIATE_LOGIN_URI_RULE);
                }
            },
        ];
    }

    /**
     * https only, local and testing too: an agent's token is sent there.
     *
     * @return list<mixed>
     */
    private static function resourceRules(): array
    {
        return ['bail', 'required', 'string', 'max:255', 'url:https', 'not_regex:/#/', function (string $attribute, mixed $value, Closure $fail) {
            $parts = parse_url((string) $value);

            if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
                $fail(self::RESOURCE_RULE);
            }
        }];
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        return $scheme.'://'.strtolower($parts['host']).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * Laravel's url rule lets a user name and password through, and a port
     * parse_url() can't read. A URI with credentials in it only ever serves
     * to dress one host up as another (https://good.test@evil.test/).
     */
    private static function parsesWithoutCredentials(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;

        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            $fail('The :attribute field must be a valid URL without a user name or password.');
        }
    }
}
