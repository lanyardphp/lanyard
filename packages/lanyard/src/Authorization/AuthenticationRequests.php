<?php

namespace Lanyard\Authorization;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * Reads the OpenID Connect side of an authorize request (OIDC Core
 * 3.1.2.1) once league has checked the client, its redirect URI and the
 * scopes. Anything that can't be served is answered at the client's
 * redirect URI.
 */
final readonly class AuthenticationRequests
{
    private const array UNSUPPORTED = ['request' => 'request_not_supported', 'request_uri' => 'request_uri_not_supported', 'registration' => 'registration_not_supported'];

    /** @internal the container builds it */
    public function __construct(private Tokens $tokens, private AuthorizationResponse $authorizationResponse, private UrlGenerator $urls, private Clients $clients) {}

    /** @param  bool  $forResource  whether it asks for a token bound to a resource, which needn't be OpenID Connect (AuthorizeController::resource()) */
    public function read(Request $request, AuthorizationRequestInterface $authRequest, Client $client, AcrLevels $levels, bool $forResource = false): AuthenticationRequest
    {
        $scopes = array_map(fn (ScopeEntityInterface $scope) => $scope->getIdentifier(), $authRequest->getScopes());

        if (! $forResource && ! in_array('openid', $scopes, true)) {
            $this->authorizationResponse->fail($authRequest, 'invalid_scope', 'This is an OpenID Connect provider: ask for the openid scope.');
        }

        if (! self::meetsPkceRequirement($authRequest, $client)) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }

        foreach (self::UNSUPPORTED as $parameter => $error) {
            if ($request->has($parameter)) {
                $this->authorizationResponse->fail($authRequest, $error, "The {$parameter} parameter is not supported.");
            }
        }

        $nonce = $request->query('nonce');

        if ($nonce !== null && (! is_string($nonce) || strlen($nonce) > 255)) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', 'The nonce must be a string of at most 255 characters.');
        }

        $prompt = array_values(array_filter(explode(' ', $this->text($request, $authRequest, 'prompt')), fn (string $value) => $value !== ''));

        if (array_diff($prompt, ['none', 'login', 'consent', 'select_account']) !== [] || (in_array('none', $prompt, true) && count($prompt) > 1)) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', 'Unknown or contradictory prompt values.');
        }

        if (in_array('select_account', $prompt, true)) {
            $this->authorizationResponse->fail($authRequest, 'account_selection_required', 'Signing in with another account means signing out first.');
        }

        $maxAge = $request->query('max_age');

        if ($maxAge !== null && (! is_string($maxAge) || ! ctype_digit($maxAge))) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', 'max_age must be a number of seconds.');
        }

        try {
            $claims = ClaimsRequest::parse($request->query('claims'))->forClient($client, array_values($scopes));
        } catch (InvalidArgumentException $exception) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', $exception->getMessage());
        }

        // An essential acr request takes the place of acr_values: asking for
        // both "is unspecified" (OIDC Core 5.5.1.1). One that can't be met is
        // "a failed authentication attempt".
        $askedAsEssential = $claims->essentialAcrValues();
        $essentialAcr = $levels->known($askedAsEssential);
        $acrValues = $askedAsEssential === [] ? explode(' ', $this->text($request, $authRequest, 'acr_values')) : $essentialAcr;

        if ($askedAsEssential !== [] && $essentialAcr === []) {
            $this->authorizationResponse->fail($authRequest, 'access_denied', 'None of the acr values asked for as essential can be met here.');
        }

        $hint = $request->query('id_token_hint');
        $hinted = $hint === null ? null : $this->subjectOfHint($hint, $client);

        if ($hint !== null && $hinted === null) {
            $this->authorizationResponse->fail($authRequest, 'invalid_request', 'The id_token_hint is not an ID token this provider issued to this client.');
        }

        $loginHint = $request->query('login_hint');

        return new AuthenticationRequest(
            nonce: $nonce,
            prompt: $prompt,
            maxAge: $maxAge === null ? null : (int) $maxAge,
            acr: $levels->weakestOf($acrValues),
            claims: $claims,
            essentialAcr: $essentialAcr,
            hintedSubject: $hinted,
            loginHint: is_string($loginHint) && $loginHint !== '' ? $loginHint : null,
            levels: $levels,
        );
    }

    /**
     * The login_hint of the authorize request a guest was sent to sign in
     * for, to fill in the login form's email address with. Empty when they
     * came from anywhere else.
     */
    public function loginHintFor(Request $request): string
    {
        $hint = $this->intendedQuery($request)['login_hint'] ?? '';

        return is_string($hint) && mb_strlen($hint) <= 255 ? $hint : '';
    }

    /**
     * The client of the authorize request a person was sent away from to
     * sign in or to confirm it's them, as stored (never fetched), to name it
     * on those pages. Null when they came from anywhere else.
     */
    public function clientFor(Request $request): ?Client
    {
        $id = $this->intendedQuery($request)['client_id'] ?? null;

        return is_string($id) ? $this->clients->stored($id) : null;
    }

    /**
     * The query of the authorize request in url.intended, where the host's
     * guest redirect and Keyring's confirm page keep it, or none.
     *
     * @return array<array-key, mixed>
     */
    private function intendedQuery(Request $request): array
    {
        $intended = $request->session()->get('url.intended');

        if (! is_string($intended) || ! str_starts_with($intended, $this->urls->route('lanyard.authorize').'?')) {
            return [];
        }

        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);

        return $query;
    }

    /** A parameter given at most once, as text, or '' without it: prompt[]=none is malformed, not a guess. */
    private function text(Request $request, AuthorizationRequestInterface $authRequest, string $name): string
    {
        $value = $request->query($name, '');

        return is_string($value) ? $value : $this->authorizationResponse->fail($authRequest, 'invalid_request', "The {$name} parameter must be given once, as text.");
    }

    /** PKCE with S256, never plain. Only a client that doesn't require PKCE may leave it out. */
    private static function meetsPkceRequirement(AuthorizationRequestInterface $authRequest, Client $client): bool
    {
        if ($authRequest->getCodeChallenge() !== null) {
            return $authRequest->getCodeChallengeMethod() === 'S256';
        }

        return ! $client->requiresPkce();
    }

    /**
     * The subject an ID token we issued to this client names, expired or
     * not. Null for anything else.
     */
    private function subjectOfHint(mixed $hint, Client $client): ?string
    {
        $claims = is_string($hint) ? $this->tokens->readHint($hint) : null;

        if ($claims === null || ! in_array($client->id, (array) ($claims['aud'] ?? []), true)) {
            return null;
        }

        return is_string($claims['sub'] ?? null) ? $claims['sub'] : null;
    }
}
