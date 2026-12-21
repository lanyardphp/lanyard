<?php

namespace Lanyard\Keyring;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Keyring\Enums\Assurance as Level;
use Keyring\Factors\EmailCode;
use Keyring\Factors\Password;
use Keyring\Factors\RecoveryCodes;
use Keyring\Factors\Totp;
use Keyring\Login\Requirement;
use Keyring\Login\StepUp;
use Keyring\Login\Verification;
use Keyring\Sessions\SessionAssurance;
use Keyring\Sessions\Sessions;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Exceptions\CannotStepUp;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Keyring's assurance levels as acr values (aal1 to aal3, NIST SP 800-63B),
 * the factors that count toward the session's level as amr (RFC 8176), and
 * Keyring's own step-up (StepUp): its challenge or enrollment page, or for
 * a silent request only the answer. Only readable during a browser request:
 * the authorize request reads it, and the code carries it to the token
 * endpoint.
 */
final readonly class KeyringAssurance implements Assurance
{
    public function __construct(
        private SessionAssurance $assurance,
        private Sessions $sessions,
        private StepUp $keyringStepUp,
    ) {}

    /**
     * The claims as Keyring's step-up docs say to read them ("Reading What
     * Was Proved"): acr and amr from what the level stands on, as Keyring's
     * step-up decided it for the requirement's moment (provedToward()), so
     * they describe the proof this authorization asked for, and auth_time
     * the oldest of the verifications amr is built from, since the claims
     * say every method in amr was proved at or after it. Proved by when the
     * person proved each one rather than when Keyring checked it, and with
     * a moment only what Keyring's freshness took as proved since then
     * (provedSince()), so auth_time is never before the moment a max_age
     * asked for.
     */
    public function context(Request $request, AssuranceRequirement $requirement): AuthenticationContext
    {
        $since = $requirement->verifiedSince ?? 0;
        $level = Level::highest(fn (Level $level) => $this->provedToward($request, $level, $since));
        $holding = $this->holding($request, $level, $since);

        return new AuthenticationContext(
            acr: strtolower($level->name),
            amr: self::amr($holding),
            authTime: $this->authTime($request, $holding, $since),
        );
    }

    /**
     * When the oldest of the verifications amr is built from was proved,
     * which an identity provider's sign in may put before Keyring checked
     * it. With a moment, only those proved since then count, as Keyring's
     * freshness has it: where it took the level in turn, what still counts
     * toward the level from before is no proof within max_age. Keyring's
     * docs leave the claim out when a factor didn't say when; Lanyard
     * always sends it, so without a moment that one counts from when it was
     * checked. With none (a session at no level, which no authorization
     * gets a code for), the latest verification the session recorded, or
     * else its sign in.
     *
     * @param  list<Verification>  $holding
     */
    private function authTime(Request $request, array $holding, int $since): int
    {
        $proved = array_filter($holding, fn (Verification $verification) => $verification->provedAt() >= $since);

        if ($proved !== []) {
            return min(array_map(self::provedOrCheckedAt(...), $proved));
        }

        return max([0, ...array_column($this->assurance->all(), 'at')]) ?: $this->signedInAt($request);
    }

    /**
     * The verifications proved since the timestamp that the level stands on,
     * as Keyring's step-up docs say to report them: none at None, and at
     * AAL1 only the one proved last that holds it, never a second factor
     * that stopped counting when AAL2 lapsed.
     *
     * @return list<Verification>
     */
    private function holding(Request $request, Level $level, int $since): array
    {
        if ($level === Level::None) {
            return [];
        }

        $proved = $this->provedToward($request, $level, $since);

        if ($level !== Level::AAL1) {
            return $proved;
        }

        usort($proved, fn (Verification $a, Verification $b) => self::provedOrCheckedAt($b) <=> self::provedOrCheckedAt($a));
        $newest = array_find($proved, fn (Verification $verification) => Requirement::aal1()->isMetBy([$verification]));

        return $newest === null ? [] : [$newest];
    }

    /**
     * What the level stands on with the timestamp, as Keyring's step-up
     * decides it (StepUp::meets()): what still counts toward the level and
     * was proved since then, by Verification::provedAt() as its freshness
     * counts it, so one proved at an unknown time (0) only counts without a
     * timestamp. Except where Keyring takes the level and the freshness in
     * turn, as the account can't freshly prove the level (a link whose sign
     * ins are never fresh beside an app, say): the level then stands on
     * what still counts toward it, and only the fresh verification on the
     * timestamp.
     *
     * @return list<Verification>
     */
    private function provedToward(Request $request, Level $level, int $since): array
    {
        $counting = $this->assurance->countingToward($level);
        $proved = array_values(array_filter($counting, fn (Verification $verification) => $verification->provedAt() >= $since));
        $requirement = Requirement::for($level);

        if ($requirement->isMetBy($proved) || ! $requirement->isMetBy($counting)) {
            return $proved;
        }

        return $this->keyringStepUp->meets($request, $level, DateTimeImmutable::createFromTimestamp($since)) ? $counting : $proved;
    }

    /** When the person proved it, or when Keyring checked it if the factor didn't say (Verification::UNKNOWN): auth_time is never left out. */
    private static function provedOrCheckedAt(Verification $verification): int
    {
        return $verification->provedAtIfKnown() ?? $verification->at;
    }

    /**
     * Keyring's step-up, decided as its keyring and keyring.fresh middleware
     * decide it, with one confirm when both a level and a max_age are asked:
     * null when the session meets the requirement, otherwise Keyring's answer
     * (the challenge page, which comes back to the authorize request when
     * done, or the enrollment page when the account can't meet the level at
     * all). Keyring answers a step-up that can't happen here with a 403,
     * returned or thrown: nothing the account counts on can confirm, the
     * person is being impersonated, or there's no enrollment page to send
     * them to. Whichever it is, that's CannotStepUp, and the client hears
     * access_denied.
     */
    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response
    {
        try {
            $response = $this->keyringStepUp->unlessMet($request, Level::fromName($requirement->acr), $this->since($requirement));
        } catch (HttpExceptionInterface $exception) {
            throw $exception->getStatusCode() === Response::HTTP_FORBIDDEN ? new CannotStepUp($exception) : $exception;
        }

        if ($response?->getStatusCode() === Response::HTTP_FORBIDDEN) {
            throw new CannotStepUp;
        }

        return $response;
    }

    /** stepUp()'s answer without starting one: no confirm attempt, no page to come back to, nothing to carry on to after enrolling. */
    public function meets(Request $request, AssuranceRequirement $requirement): bool
    {
        return $this->keyringStepUp->meets($request, Level::fromName($requirement->acr), $this->since($requirement));
    }

    public function levels(): array
    {
        return ['aal1', 'aal2', 'aal3'];
    }

    /**
     * @param  list<Verification>  $verifications
     * @return list<string>
     */
    public static function amr(array $verifications): array
    {
        $amr = array_merge(...array_map(fn (Verification $verification): array => match (true) {
            $verification->factor === Password::KEY => ['pwd'],
            in_array($verification->factor, [Totp::KEY, EmailCode::KEY, RecoveryCodes::KEY], true) => ['otp'],
            $verification->phishingResistant => [$verification->deviceBound ? 'hwk' : 'swk'],
            default => [],
        }, $verifications));

        if (Requirement::factors(2)->isMetBy($verifications)) {
            $amr[] = 'mfa';
        }

        return array_values(array_unique($amr));
    }

    /** The requirement's moment as Keyring's StepUp takes it: Lanyard counts it as Keyring's step-up docs say, so it stays put while the person confirms. */
    private function since(AssuranceRequirement $requirement): ?DateTimeImmutable
    {
        return $requirement->verifiedSince === null ? null : DateTimeImmutable::createFromTimestamp($requirement->verifiedSince);
    }

    private function signedInAt(Request $request): int
    {
        return $this->sessions->current($request)->authenticatedAt ?? throw new LogicException('A Keyring user without a Keyring session.');
    }
}
