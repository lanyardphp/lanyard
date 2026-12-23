<?php

namespace Lanyard\Authorization;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * prompt=none: the client must get an error back instead of any page the
 * provider or the host would show (OIDC Core 3.1.2.6). One place decides
 * which: login_required when the person has to sign in or verify again,
 * interaction_required for any other page.
 *
 * @internal
 */
final readonly class SilentRequests
{
    public function __construct(private AuthorizationResponse $authorizationResponse) {}

    /** Only a prompt given once, as text, is prompt=none; prompt[]=none is malformed, not a guess. */
    public static function isSilent(Request $request): bool
    {
        $prompt = $request->query('prompt');

        return is_string($prompt) && in_array('none', explode(' ', $prompt), true);
    }

    public function refuse(AuthorizationRequestInterface $authRequest, bool $mustSignIn, string $reason): RedirectResponse
    {
        return $this->authorizationResponse->error($authRequest, $mustSignIn ? 'login_required' : 'interaction_required', $reason);
    }

    public function fail(AuthorizationRequestInterface $authRequest, bool $mustSignIn, string $reason): never
    {
        throw new HttpResponseException($this->refuse($authRequest, $mustSignIn, $reason));
    }
}
