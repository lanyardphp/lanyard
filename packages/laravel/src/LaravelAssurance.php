<?php

namespace Lanyard\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Laravel\Assurance\Level;
use Lanyard\Laravel\Assurance\Verification;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Open, not assumed: the levels the host declares it can reach
 * (lanyard-laravel.levels), judged by Keyring's rules from what the host
 * session proved: the password a sign in or a confirmation counts, and
 * whatever the host recorded through Proofs (or a hook did). With nothing
 * recorded, a password sign in is aal1 with amr ["pwd"]. A step-up is the
 * declared level's route, which comes back to the authorize request.
 *
 * @internal
 */
final readonly class LaravelAssurance implements Assurance
{
    private const string LEVELS = 'lanyard-laravel.levels';

    public function __construct(
        private LaravelSessions $sessions,
        private Repository $config,
        private Redirector $redirector,
        private Router $router,
    ) {}

    /**
     * As Keyring's step-up docs say to read what was proved: acr the
     * strongest declared level what was proved since the requirement's
     * moment reaches, amr the methods it stands on (plus mfa for two
     * factors), and auth_time the oldest of those, since the claims say
     * every method in amr was proved at or after it.
     */
    public function context(Request $request, AssuranceRequirement $requirement): AuthenticationContext
    {
        $verifications = $this->provedSince($request, $requirement);
        $level = $this->reachedBy($verifications) ?? throw new LogicException('This browser\'s session reaches none of the declared levels: Lanyard asks meets() before context().');
        $standsOn = $this->standsOn($level, $verifications);

        return new AuthenticationContext($level->value, self::amr($standsOn), min(array_map(fn (Verification $verification) => $verification->at, $standsOn)));
    }

    /** The declared level's route (lanyard-laravel.levels), coming back to the authorize request (url.intended). */
    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response
    {
        if ($this->meets($request, $requirement)) {
            return null;
        }

        $route = $this->routeTo($requirement->acr);
        $this->redirector->setIntendedUrl($request->fullUrl());

        return $this->redirector->route($route);
    }

    public function meets(Request $request, AssuranceRequirement $requirement): bool
    {
        $reached = $this->reachedBy($this->provedSince($request, $requirement));

        return $reached !== null && AcrLevels::of($this)->meets($reached->value, $requirement->acr);
    }

    public function levels(): array
    {
        return array_map(fn (Level $level) => $level->value, $this->declared());
    }

    /**
     * The levels in lanyard-laravel.levels, weakest first.
     *
     * @return non-empty-list<Level>
     */
    private function declared(): array
    {
        $names = array_keys((array) $this->config->get(self::LEVELS));
        $unknown = array_diff($names, array_column(Level::cases(), 'value'));

        if ($names === [] || $unknown !== []) {
            throw new LogicException(sprintf(
                '%s in config/lanyard-laravel.php declares the levels your app can reach, each with the route that steps a signed-in person up to it, from aal1, aal2 and aal3 (%s). Declare at least one, such as \'aal1\' => \'password.confirm\'.',
                self::LEVELS,
                $unknown === [] ? 'it declares none' : 'unknown: '.implode(', ', $unknown),
            ));
        }

        /** @var non-empty-list<Level> */
        return array_values(array_filter(Level::cases(), fn (Level $level) => in_array($level->value, $names, true)));
    }

    private function routeTo(string $acr): string
    {
        $key = self::LEVELS.".{$acr}";
        $route = $this->config->get($key);

        if (! is_string($route) || ! $this->router->has($route)) {
            throw new LogicException(sprintf(
                '%s in config/lanyard-laravel.php names the route that steps a signed-in person up to %s, and your app has no route named "%s". Name one of your routes there (password.confirm for aal1, as Breeze and Fortify name theirs), or take %s out of the levels your app declares.',
                $key,
                $acr,
                is_string($route) ? $route : '',
                $acr,
            ));
        }

        return $route;
    }

    /**
     * What this browser's session proved since the requirement's moment:
     * nothing when it has no live session of the guard's user.
     *
     * @return list<Verification>
     */
    private function provedSince(Request $request, AssuranceRequirement $requirement): array
    {
        $verifications = $this->sessions->liveIn($request->session())?->verifications() ?? [];

        return array_values(array_filter($verifications, fn (Verification $verification) => $verification->at >= ($requirement->verifiedSince ?? 0)));
    }

    /** @param  list<Verification>  $verifications */
    private function reachedBy(array $verifications): ?Level
    {
        return array_find(array_reverse($this->declared()), fn (Level $level) => $level->isMetBy($verifications));
    }

    /**
     * The verifications the level stands on: at aal1 only the newest factor,
     * as Keyring's step-up docs say, so a second factor that doesn't make the
     * level isn't listed beside the one that does.
     *
     * @param  list<Verification>  $verifications
     * @return non-empty-list<Verification>
     */
    private function standsOn(Level $level, array $verifications): array
    {
        $counted = $level->counted($verifications);

        if ($level === Level::AAL1) {
            usort($counted, fn (Verification $a, Verification $b) => $b->at <=> $a->at);
            $counted = [$counted[0]];
        }

        /** @var non-empty-list<Verification> */
        return $counted;
    }

    /**
     * @param  list<Verification>  $verifications
     * @return list<string>
     */
    private static function amr(array $verifications): array
    {
        $amr = array_values(array_unique(array_map(fn (Verification $verification) => $verification->proof->method, $verifications)));

        return count(Verification::categoriesIn($verifications)) >= 2 ? [...$amr, 'mfa'] : $amr;
    }
}
