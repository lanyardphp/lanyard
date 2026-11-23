<?php

namespace Lanyard\SecurityEvents;

use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\PublicConnection;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;

/**
 * RFC 8935 push of one SSF delivery (SsfDeliveries): its SET, the same
 * bytes on every attempt, POSTed to its stream's endpoint as the stream is
 * when the attempt is made. 200 or 202 delivers it. A network error, a 5xx,
 * a 408 or a 429 is tried again on the ladder (BACKOFF), or after the
 * Retry-After the receiver sent when that's longer, cut to what is left of
 * the 3 hours since signing (WITHIN_SECONDS), which SigningKeys' retention
 * of retired keys assumes. Anything else (a redirect, never followed, any
 * other answer, a connection that reached a special-use address outside
 * local and testing) fails it, with the receiver's err (RFC 8935 2.4). At
 * most MAX_ANSWER_BYTES of an answer is read, as sent: one over that
 * counts by its status and headers alone.
 *
 * Its payload is the delivery's ID, and the row decides each attempt, so a
 * second copy, or one that runs after the delivery ended, sends nothing.
 *
 * Behind a circuit breaker on each receiver, as back-channel logout is
 * (ThrottlePerClient, with its numbers and a count of its own): once ten
 * attempts at one client's pushes failed within five minutes (a network
 * error, a 5xx, a 408 or a 429), its other pushes wait out those five
 * minutes, spending none of their attempts, instead of each holding a
 * worker on Lanyard's queue for a timeout. An answer closes it again.
 */
class PushSecurityEvent implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    /** Attempts at one delivery in all, the sweep's included. */
    public const int ATTEMPTS = 7;

    /**
     * Seconds before the second attempt, the third...: without a
     * Retry-After, the seventh comes 2 h 21 min 10 s after the first.
     *
     * @var non-empty-list<int>
     */
    public const array BACKOFF = [10, 60, 300, 900, 3600, 3600];

    /** No attempt after the first comes later than this after signing. */
    public const int WITHIN_SECONDS = 3 * 3600;

    /** The most of a receiver's answer read, as sent (never inflated): err and description are a few words. */
    public const int MAX_ANSWER_BYTES = 4096;

    private const string CONTENT_TYPE = 'application/secevent+jwt';

    /** The breaker's count of a receiver's failed pushes, apart from its back-channel one's (ThrottlePerClient), with the same numbers. */
    private const string BREAKER = 'lanyard_ssf:';

    public int $timeout = 30;

    /**
     * @param  DateTimeImmutable  $retryUntil  when the queue stops trying this copy (SsfDeliveries gives each one the 24 hours a SET lasts): by time, since the breaker's waits are releases, which tries would count; the row bounds the attempts across copies
     */
    public function __construct(public readonly int $deliveryId, public readonly DateTimeImmutable $retryUntil) {}

    public function handle(SsfDeliveries $deliveries, Factory $http, Repository $config, HttpsRequirement $https, ClockInterface $clock, RateLimiter $limiter): void
    {
        $pending = $deliveries->pending($this->deliveryId);

        if ($pending === null) {
            return;
        }

        $breaker = self::BREAKER.$pending->client_id;

        if (self::holdsBack($limiter, $pending->client_id)) {
            $this->release($limiter->availableIn($breaker) + 3);

            return;
        }

        $delivery = $deliveries->attempt($pending);

        if ($delivery === null) {
            return;
        }

        $connection = new PublicConnection($https->applies());
        $tooBig = false;
        $answered = null;

        try {
            $response = $http->withBody($delivery->set, self::CONTENT_TYPE)
                ->accept('application/json')
                ->timeout(5)
                ->withoutRedirecting()
                // curl stops reading an answer that announces or reaches more than MAX_ANSWER_BYTES as sent
                // (Guzzle aborts when progress answers true), and never inflates one, so a small compressed
                // body can't grow either; such an answer counts by its status and headers alone.
                ->withOptions([
                    'decode_content' => false,
                    'on_headers' => function (ResponseInterface $answer) use (&$answered): void {
                        $answered = $answer;
                    },
                    'progress' => function (int $expected, int $received) use (&$tooBig): bool {
                        return $tooBig = $expected > self::MAX_ANSWER_BYTES || $received > self::MAX_ANSWER_BYTES;
                    },
                ])
                ->withOptions($connection->options())
                ->when($delivery->authorization, fn (PendingRequest $request, string $header) => $request->withHeaders(['Authorization' => $header]))
                ->when($config->get('lanyard.ca_bundle'), fn (PendingRequest $request, string $ca) => $request->withOptions(['verify' => $ca]))
                ->post($delivery->endpoint_url);
        } catch (ConnectionException|RequestException $exception) {
            if ($tooBig && $answered !== null) {
                $response = new Response($answered);
            } elseif ($connection->wasRefused()) {
                $this->giveUp($deliveries, $delivery, null, $connection->refusal()->getMessage());

                return;
            } else {
                $limiter->hit($breaker, ThrottlePerClient::WINDOW_SECONDS);
                $this->tryAgain($deliveries, $delivery, null, $exception->getMessage(), $clock);

                return;
            }
        }

        if (SendLogoutToken::isWorthAnotherTry($response)) {
            $limiter->hit($breaker, ThrottlePerClient::WINDOW_SECONDS);
            $this->tryAgain($deliveries, $delivery, $response, "The receiver answered {$response->status()}.", $clock);

            return;
        }

        $limiter->clear($breaker);

        if (in_array($response->status(), [200, 202], true)) {
            $deliveries->delivered($delivery, $response->status());

            return;
        }

        $this->giveUp($deliveries, $delivery, $response->status(), $tooBig
            ? "The receiver answered {$response->status()}, with more than ".self::MAX_ANSWER_BYTES.' bytes, unread.'
            : self::refusal($response));
    }

    /** Whether this client's pushes are being held back right now. */
    public static function holdsBack(RateLimiter $limiter, string $clientId): bool
    {
        return $limiter->tooManyAttempts(self::BREAKER.$clientId, ThrottlePerClient::FAILURES);
    }

    /**
     * The seconds until the next attempt at this delivery, after the one it
     * just had: the ladder's, or the receiver's Retry-After when that's
     * longer, but never past the 3 hours since signing. Null when no
     * attempt is left in them.
     */
    public static function waitAfter(stdClass $delivery, ?Response $response, ClockInterface $clock): ?int
    {
        $left = $delivery->signed_at + self::WITHIN_SECONDS - $clock->now()->getTimestamp();

        if ($delivery->attempts >= self::ATTEMPTS || $left <= 0) {
            return null;
        }

        $asked = $response === null ? 0 : SendLogoutToken::retryAfter($response, $clock);

        return min(max(self::BACKOFF[$delivery->attempts - 1], $asked), $left);
    }

    private function tryAgain(SsfDeliveries $deliveries, stdClass $delivery, ?Response $response, string $error, ClockInterface $clock): void
    {
        $wait = self::waitAfter($delivery, $response, $clock);

        if ($wait === null) {
            $this->giveUp($deliveries, $delivery, $response?->status(), $error);

            return;
        }

        $deliveries->retryLater($delivery, $wait, $response?->status(), $error);
        $this->release($wait);
    }

    /** Failed, and the job with it, so the host's failed jobs and exception reports show it, as a back-channel one's do. */
    private function giveUp(SsfDeliveries $deliveries, stdClass $delivery, ?int $status, string $error): void
    {
        $deliveries->fail($delivery, $status, $error);

        $this->fail(new RuntimeException("SET delivery {$delivery->id} to client {$delivery->client_id} failed: {$error}"));
    }

    /** The receiver's err and description (RFC 8935 2.4), or its status when it sent none. */
    private static function refusal(Response $response): string
    {
        $err = $response->json('err');
        $description = $response->json('description');

        if (! is_string($err) || $err === '') {
            return "The receiver answered {$response->status()}.";
        }

        return is_string($description) && $description !== '' ? "{$err}: {$description}" : $err;
    }
}
