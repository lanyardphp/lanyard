<?php

namespace Lanyard\SecurityEvents;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Lanyard\Exceptions\OutOfAttempts;
use Lanyard\Models\Client;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\PublicConnection;
use Lanyard\Signing\Tokens;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;

/**
 * OIDC Back-Channel Logout: POST a logout token to the client's
 * backchannel_logout_uri, for one delivery (LogoutDeliveries). Every attempt
 * signs a token with the delivery's jti, so a retry or a second copy of the
 * job never sends the client a different one, expiring two minutes after
 * that attempt. Any 2xx delivers it. A network error, a 5xx, a 408 or a 429
 * is tried again with backoff, or after the Retry-After the client sent when
 * that's longer, unless the client's circuit breaker holds its deliveries
 * back (ThrottlePerClient); anything else (a redirect, any other 4xx, a
 * connection that reached a special-use address outside local and testing)
 * is a refusal, recorded without another try. An answer is never
 * inflated, and curl stops reading one that announces or reaches more than
 * MAX_ANSWER_BYTES as sent (it may have buffered a little more by then):
 * such an answer counts by its status and headers alone, its body never
 * recorded.
 */
class SendLogoutToken implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    /** Attempts at one delivery in all, the sweep's included. */
    public const int ATTEMPTS = 5;

    /** Past this many bytes of a client's answer, as sent (never inflated), curl stops reading it: only its status and headers are acted on. */
    public const int MAX_ANSWER_BYTES = 4096;

    /** An HTTP date as RFC 9110 5.6.7 has senders write it (IMF-fixdate). */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    /** @var non-empty-list<int> seconds before the second attempt, the third... */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 30;

    /** The delivery as this run read it first: its attempt is taken from this reading, so two copies at once take one. */
    private ?stdClass $delivery = null;

    /**
     * @param  DateTimeImmutable  $retryUntil  when the queue stops trying this copy (LogoutDeliveries gives each one three hours): by time, since the breaker's waits are releases, which a worker's --tries would count
     */
    public function __construct(public readonly int $deliveryId, public readonly DateTimeImmutable $retryUntil) {}

    /**
     * Built by the queue through the container, around handle(), from the
     * delivery as this run reads it first (delivery()).
     *
     * @return list<class-string>
     */
    public function middleware(): array
    {
        return [ThrottlePerClient::class];
    }

    /** The delivery as this run read it first, or null when it isn't owed (any more). */
    public function delivery(LogoutDeliveries $deliveries): ?stdClass
    {
        return $this->delivery ??= $deliveries->pending($this->deliveryId);
    }

    public function handle(Tokens $tokens, LogoutDeliveries $deliveries, Factory $http, Repository $config, HttpsRequirement $https, ClockInterface $clock): void
    {
        $delivery = $this->takeAttempt($deliveries);

        if ($delivery === null) {
            return;
        }

        $uri = Client::query()->notRevoked()->whereKey($delivery->client_id)->value('backchannel_logout_uri');

        if (! is_string($uri) || $uri === '') {
            $deliveries->done($delivery);

            return;
        }

        $connection = new PublicConnection($https->applies());
        $tooBig = false;
        $answered = null;

        try {
            $response = $this->post($http, $config, $uri, $tokens->logoutToken($delivery->client_id, $delivery->sub, $delivery->sid, $delivery->jti), $connection, $tooBig, $answered);
        } catch (ConnectionException|RequestException $exception) {
            if ($tooBig && $answered !== null) {
                // Its status and headers only: what was read of the body is no more the client's answer than the rest.
                $response = new Response($answered->withBody(Utils::streamFor('')));
            } elseif ($connection->wasRefused()) {
                $this->giveUp($deliveries, $delivery, $connection->refusal());

                return;
            } else {
                $this->tryAgain($deliveries, $delivery, $exception, $clock);
            }
        }

        if ($response->successful()) {
            $deliveries->delivered($delivery);

            return;
        }

        if (self::isWorthAnotherTry($response)) {
            $this->tryAgain($deliveries, $delivery, new RequestException($response), $clock);
        }

        $this->giveUp($deliveries, $delivery, new RequestException($response));
    }

    /** This run's attempt at the delivery, or null when there is none to take. */
    private function takeAttempt(LogoutDeliveries $deliveries): ?stdClass
    {
        $delivery = $this->delivery($deliveries);

        return $delivery === null ? null : $deliveries->attempt($delivery);
    }

    /** A server error, or a client asking for the same request later (408 Request Timeout, 429 Too Many Requests). */
    public static function isWorthAnotherTry(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), [408, 429], true);
    }

    /**
     * How long a failed attempt at this delivery waits for the next one: its
     * backoff, or the client's Retry-After when that's longer, but never
     * longer than the last backoff, so a client can't park its delivery
     * for days and the sweep (LogoutDeliveries) never sends it any sooner.
     */
    public function waitAfter(stdClass $delivery, Throwable $failure, ClockInterface $clock): int
    {
        $backoff = $this->backoff[min($delivery->attempts, count($this->backoff) - 1)];
        $asked = $failure instanceof RequestException ? self::retryAfter($failure->response, $clock) : 0;

        return max($backoff, min($asked, max($this->backoff)));
    }

    /**
     * The seconds a Retry-After header asks for (RFC 9110 10.2.3: a number of
     * seconds, or an HTTP date), or none when it has neither.
     *
     * ponytail: IMF-fixdate only; RFC 850 and asctime dates, which only old
     * senders write, get the plain backoff. Parse them here if a client needs it.
     */
    public static function retryAfter(Response $response, ClockInterface $clock): int
    {
        $value = $response->header('Retry-After');

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE, $value, new DateTimeZone('UTC'));

        // createFromFormat() moves a wrong weekday on to the next such day and
        // rolls 31 Feb or 25:00 over, so only a date that reads back as sent is one.
        if ($date === false || $date->format(self::HTTP_DATE) !== $value) {
            return 0;
        }

        return $date->getTimestamp() - $clock->now()->getTimestamp();
    }

    /**
     * @param  bool  $tooBig  set when curl stopped reading an answer over MAX_ANSWER_BYTES
     * @param  ResponseInterface|null  $answered  the answer's status and headers, once they came
     */
    private function post(Factory $http, Repository $config, string $uri, string $logoutToken, PublicConnection $connection, bool &$tooBig, ?ResponseInterface &$answered): Response
    {
        return $http->asForm()->timeout(5)->withoutRedirecting()
            // curl stops reading an answer that announces or reaches more than MAX_ANSWER_BYTES as sent
            // (Guzzle aborts when progress answers true), and never inflates one, so a small compressed
            // body can't grow either; such an answer counts by its status and headers alone (as PushSecurityEvent).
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
            ->when($config->get('lanyard.ca_bundle'), fn ($request, string $ca) => $request->withOptions(['verify' => $ca]))
            ->post($uri, ['logout_token' => $logoutToken]);
    }

    /**
     * Thrown, so the client's breaker counts it and the queue tries again
     * after waitAfter(), when the delivery records its next attempt as due.
     * When that was the last attempt, the delivery fails, and so does the
     * job, through the breaker (OutOfAttempts).
     */
    private function tryAgain(LogoutDeliveries $deliveries, stdClass $delivery, Throwable $failure, ClockInterface $clock): never
    {
        if ($delivery->attempts < self::ATTEMPTS) {
            // From the delivery as this run read it first, as the breaker reads it, so both wait the same.
            $deliveries->retryLater($delivery, $this->waitAfter($this->delivery($deliveries) ?? $delivery, $failure, $clock));

            throw $failure;
        }

        $deliveries->fail($delivery, $failure->getMessage());

        throw OutOfAttempts::delivering($delivery->id, $delivery->client_id, self::ATTEMPTS, $failure);
    }

    private function giveUp(LogoutDeliveries $deliveries, stdClass $delivery, Throwable $reason): void
    {
        $deliveries->fail($delivery, $reason->getMessage());

        $this->fail($reason);
    }
}
