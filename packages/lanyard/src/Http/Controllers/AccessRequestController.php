<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;

/**
 * POST {prefix}/access-requests: the no-access page's form, and the
 * launcher's (Launcher::requestableBy()), through the CSRF check every form
 * gets. The guard's signed-in person asks to use the app, for themselves
 * alone: nothing in the form names who the request is for. A refusal is the
 * same whatever the reason the app can't be asked for
 * (AccessRequests::request()), and either way the browser goes back to the
 * authorize request the page came from, built from that request's own
 * parameters, or, from the launcher, which sends the app's client_id alone,
 * to the host's launcher page (lanyard.launcher_path): never to a URL the
 * form gives. Asking is limited per person (lanyard.rate_limits).
 */
final readonly class AccessRequestController
{
    /**
     * The authorize request's parameters the page carries and the way back
     * is built from (OIDC Core 3.1.2.1 and 5.5, RFC 7636 4.3, RFC 8707 2);
     * the client_id among them is the app asked for.
     */
    public const array AUTHORIZE_PARAMETERS = [
        'response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'response_mode', 'nonce', 'display', 'prompt', 'max_age',
        'ui_locales', 'claims_locales', 'id_token_hint', 'login_hint', 'acr_values', 'claims', 'code_challenge', 'code_challenge_method',
        'resource',
    ];

    /** lanyard.rate_limits.access_requests_per_person_per_hour when a host's published rate_limits array, which replaces the package's whole, leaves it out. */
    private const int REQUESTS_PER_PERSON_PER_HOUR = 10;

    private const int AN_HOUR = 3600;

    public function __construct(private Factory $auth, private Repository $config, private RateLimiter $limiter, private Redirector $redirector) {}

    public function __invoke(Request $request, AccessRequests $accessRequests): RedirectResponse
    {
        $guard = $this->config->get('lanyard.guard');
        $user = $this->auth->guard($guard)->user() ?? throw new AuthenticationException('Unauthenticated.', [$guard]);
        $parameters = self::authorizeParameters($request);
        $back = isset($parameters['redirect_uri'])
            ? $this->redirector->route('lanyard.authorize', $parameters, 303)
            : $this->redirector->to((string) $this->config->get('lanyard.launcher_path'), 303);

        try {
            $this->ask($request, $accessRequests, (string) $user->getAuthIdentifier(), $parameters['client_id'] ?? '');
        } catch (ValidationException $refusal) {
            return $back->withErrors($refusal->errors())->withInput($request->only('reason'));
        }

        return $back;
    }

    /**
     * The person asks to use the app, with the request's reason, within
     * their limit: this form's step, and a frontend's answer to the
     * no-access page (InteractionController).
     *
     * @throws ThrottleRequestsException past the limit
     * @throws ValidationException when the app can't be asked for or the reason isn't one
     */
    public function ask(Request $request, AccessRequests $accessRequests, string $userId, string $clientId): void
    {
        $this->throttle($userId);

        $accessRequests->request($userId, $clientId, $this->reason($request));
    }

    /**
     * The authorize parameters the request has, each given once, as text:
     * on the authorize request itself (GET) from its query alone, where
     * league and AuthenticationRequests read them too, never a body that a
     * JSON Content-Type would put first; on a form's POST from its input.
     *
     * @return array<string, string>
     */
    public static function authorizeParameters(Request $request): array
    {
        $input = in_array($request->getMethod(), ['GET', 'HEAD'], true)
            ? Arr::only($request->query->all(), self::AUTHORIZE_PARAMETERS)
            : $request->only(self::AUTHORIZE_PARAMETERS);

        return array_filter($input, is_string(...));
    }

    /** Every attempt counts, refused or not, so the route can't be used to try app after app either. */
    private function throttle(string $userId): void
    {
        $key = "lanyard-access-requests|{$userId}";

        if ($this->limiter->tooManyAttempts($key, $this->config->get('lanyard.rate_limits.access_requests_per_person_per_hour', self::REQUESTS_PER_PERSON_PER_HOUR))) {
            $seconds = $this->limiter->availableIn($key);

            throw new ThrottleRequestsException("Too many access requests: try again in {$seconds} seconds.", headers: ['Retry-After' => $seconds]);
        }

        $this->limiter->hit($key, self::AN_HOUR);
    }

    /** @throws ValidationException */
    private function reason(Request $request): ?string
    {
        $reason = $request->input('reason');

        if ($reason !== null && ! is_string($reason)) {
            throw ValidationException::withMessages(['reason' => 'A reason (reason) is text.']);
        }

        return $reason;
    }
}
