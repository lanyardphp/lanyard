<?php

namespace Lanyard\Authorization;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Lanyard\Signing\Tokens;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Http\Message\ResponseInterface;

/**
 * What the authorization endpoint sends back to a client's redirect URI.
 * Every answer names this provider as iss (RFC 9207 2), so a client that
 * talks to several can tell which one answered, and an error carries only
 * what OIDC Core 3.1.2.6 lists: league would add a "hint" of its own.
 *
 * @internal
 */
final readonly class AuthorizationResponse
{
    public function __construct(private Tokens $tokens, private Redirector $redirector) {}

    /** League's redirect with the code and the state. */
    public function code(ResponseInterface $response): RedirectResponse
    {
        return $this->redirector->away($this->url($response->getHeaderLine('Location'), []));
    }

    /** An error, sent to a redirect URI already known to be the client's. */
    public function error(AuthorizationRequestInterface $authRequest, string $error, string $description): RedirectResponse
    {
        return $this->redirector->away($this->errorUrl($authRequest, $error, $description));
    }

    /** Where error() sends the browser, for a page to link to. */
    public function errorUrl(AuthorizationRequestInterface $authRequest, string $error, string $description): string
    {
        $redirectUri = $authRequest->getRedirectUri() ?? throw new LogicException('An error is only sent to a redirect_uri the request names.');

        return $this->url($redirectUri, ['error' => $error, 'error_description' => $description, 'state' => $authRequest->getState()]);
    }

    public function fail(AuthorizationRequestInterface $authRequest, string $error, string $description): never
    {
        throw new HttpResponseException($this->error($authRequest, $error, $description));
    }

    /** @param  array<string, string|null>  $parameters  null ones are left out */
    private function url(string $uri, array $parameters): string
    {
        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query([...$parameters, 'iss' => $this->tokens->issuer()]);
    }
}
