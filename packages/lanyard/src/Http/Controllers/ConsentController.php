<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * POST {prefix}/consent: the consent page's answer (ConsentPage), through
 * the CSRF check every form gets. The guard's signed-in person approves or
 * denies the authorize request the page came from, for themselves alone:
 * the answer is kept in their session for that request, known by its
 * parameters, and the browser goes back to it, built from those parameters,
 * never to a URL the form gives. AuthorizeController takes the answer there
 * once (decided()), after every check has run again: an approval remembers
 * the consent and the code goes; a denial sends the client access_denied at
 * its validated redirect URI. Only decision=approve approves.
 *
 * @internal
 */
final readonly class ConsentController
{
    /** Where the session keeps the latest answer, one at a time. */
    private const string DECISION = 'lanyard.consent';

    /** How long an answer waits for its authorize request. */
    private const int DECISION_TTL = 600;

    public function __construct(private Factory $auth, private Repository $config, private Redirector $redirector, private ClockInterface $clock) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $guard = $this->config->get('lanyard.guard');
        $user = $this->auth->guard($guard)->user() ?? throw new AuthenticationException('Unauthenticated.', [$guard]);
        $parameters = AccessRequestController::authorizeParameters($request);

        self::decide($request, $parameters, (string) $user->getAuthIdentifier(), $request->input('decision') === 'approve', $this->clock->now()->getTimestamp());

        return $this->redirector->route('lanyard.authorize', $parameters, 303);
    }

    /**
     * Keeps the person's answer to the authorize request with these
     * parameters for decided(), in place of any earlier one: the page's
     * form, and a frontend's answer (InteractionController).
     *
     * @param  array<string, string>  $parameters
     */
    public static function decide(Request $request, array $parameters, string $userId, bool $approved, int $now): void
    {
        $request->session()->put(self::DECISION, [
            'request' => self::requestKey($parameters),
            'user' => $userId,
            'approved' => $approved,
            'at' => $now,
        ]);
    }

    /**
     * The person's answer to this authorize request, taken once: true when
     * they approved, false when they denied, null when there is none (or
     * it was someone else's, or too old). An answer to another request
     * stays for that one.
     */
    public static function decided(Request $request, string $userId, int $now): ?bool
    {
        $decision = $request->session()->get(self::DECISION);

        if (! is_array($decision) || ($decision['request'] ?? null) !== self::requestKey(AccessRequestController::authorizeParameters($request))) {
            return null;
        }

        $request->session()->forget(self::DECISION);

        if (($decision['user'] ?? null) !== $userId || ! is_int($decision['at'] ?? null) || $decision['at'] < $now - self::DECISION_TTL) {
            return null;
        }

        return ($decision['approved'] ?? false) === true;
    }

    /** @param  array<string, string>  $parameters */
    private static function requestKey(array $parameters): string
    {
        ksort($parameters);

        return hash('sha256', http_build_query($parameters));
    }
}
