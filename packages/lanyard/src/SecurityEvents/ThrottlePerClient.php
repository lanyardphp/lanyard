<?php

namespace Lanyard\SecurityEvents;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use Lanyard\Exceptions\OutOfAttempts;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * A circuit breaker on each client's back-channel endpoint: once attempts at
 * one client's deliveries have failed (a network error, a 5xx, a 408 or a
 * 429: a client asking to slow down is slowed down) ten times within five
 * minutes, its other deliveries wait out those five minutes, spending none
 * of their attempts, instead of each holding a worker for the length of a
 * timeout. An answer from the client closes it again.
 *
 * Before it opens, a failed attempt is tried again after the wait the job
 * gives it, in seconds, where ThrottlesExceptions counts whole minutes. A
 * delivery's last failed attempt fails its job here, so the breaker isn't
 * closed as though the client had answered.
 *
 * SendLogoutToken's middleware, built by the queue through the container for
 * each run: a run whose delivery isn't owed any more goes through untouched.
 *
 * @internal
 */
final class ThrottlePerClient extends ThrottlesExceptions
{
    public const int FAILURES = 10;

    public const int WINDOW_SECONDS = 300;

    private const string KEY_PREFIX = 'lanyard_backchannel:';

    /** @var Closure(Throwable): int the seconds an attempt that failed this way waits for the next one */
    private Closure $waitAfter;

    public function __construct(private readonly LogoutDeliveries $deliveries, private readonly ClockInterface $clock)
    {
        parent::__construct(self::FAILURES, self::WINDOW_SECONDS);

        $this->withPrefix(self::KEY_PREFIX)
            ->when(fn (Throwable $failure) => $failure instanceof ConnectionException || $failure instanceof RequestException || $failure instanceof OutOfAttempts)
            ->failWhen(OutOfAttempts::class)
            ->report();
    }

    /**
     * @param  SendLogoutToken  $job
     * @param  callable  $next
     */
    public function handle($job, $next): mixed
    {
        $delivery = $job->delivery($this->deliveries);

        if ($delivery === null) {
            return $next($job);
        }

        $this->by($delivery->client_id);
        $this->waitAfter = fn (Throwable $failure) => $job->waitAfter($delivery, $failure, $this->clock);

        return parent::handle($job, $next);
    }

    /** Whether this client's deliveries are being held back right now. */
    public static function holdsBack(RateLimiter $limiter, string $clientId): bool
    {
        return $limiter->tooManyAttempts(self::KEY_PREFIX.$clientId, self::FAILURES);
    }

    protected function getTimeUntilNextRetryAfterException(Throwable $throwable): int
    {
        return ($this->waitAfter)($throwable);
    }
}
