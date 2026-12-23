<?php

namespace Lanyard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Lanyard\Authorization\SilentRequests;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\Servers;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * prompt=none for what the host's own middleware answers before the
 * authorize controller runs (an enrollment or a password-change gate):
 * listed in front of the browser middleware, it turns any page or redirect
 * the host would show into the client's error (SilentRequests). Let
 * through as they are: a redirect to the client's validated redirect URI
 * (the controller's answer), a redirect back to this same authorize URL (the
 * host ending a dead session, which carries on as a guest), and any 4xx or
 * 5xx. Cookies the host set are kept, so a session it rotated isn't lost,
 * and so is what it wrote to the session on the way (a status it flashed
 * for the page it would have shown): this comes after the session is saved.
 * When the request doesn't validate, the page goes through and league's
 * error shows at the provider, as it would without prompt=none.
 *
 * @internal
 */
final readonly class AnswerSilentRequests
{
    public function __construct(private Servers $servers, private SilentRequests $silent, private Factory $auth, private Repository $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! SilentRequests::isSilent($request) || $response->isClientError() || $response->isServerError() || $this->isBackHere($request, $response)) {
            return $response;
        }

        $authRequest = $this->validated($request);

        if ($authRequest === null || $this->isForTheClient($authRequest, $response)) {
            return $response;
        }

        $guest = $this->auth->guard($this->config->get('lanyard.guard'))->guest();
        $error = $this->silent->refuse($authRequest, $guest, 'The user has to do something at the provider first.');

        foreach ($response->headers->getCookies() as $cookie) {
            $error->headers->setCookie($cookie);
        }

        return $error;
    }

    /** The authorize request, once league has checked it names its client's redirect URI; null otherwise. */
    private function validated(Request $request): ?AuthorizationRequestInterface
    {
        try {
            $authRequest = $this->servers->authorization($request)->validateAuthorizationRequest(Psr7::request($request));
        } catch (OAuthServerException) {
            return null;
        }

        return $authRequest->getRedirectUri() === null ? null : $authRequest;
    }

    private function isBackHere(Request $request, Response $response): bool
    {
        return $response->isRedirect($request->fullUrl());
    }

    private function isForTheClient(AuthorizationRequestInterface $authRequest, Response $response): bool
    {
        $redirectUri = (string) $authRequest->getRedirectUri();
        $location = (string) $response->headers->get('Location');

        return $response->isRedirection() && str_starts_with($location, $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?'));
    }
}
