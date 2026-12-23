<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Signals\ReceivedSignals;
use Lanyard\Signals\SignalRefused;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/signals: security event tokens pushed to the IdP (RFC 8935),
 * one per request in its own media type, answered 202 with no body,
 * or 400 with RFC 8935 section 2.4's {err, description}, or 503 with
 * Retry-After while the sender's keys can't be had. The body is read
 * only up to MAX_BYTES. Requests count per address before anything is
 * verified, and per sender only for a SET that passed every check and is
 * new, so neither junk under a sender's iss nor a SET it signed for
 * another receiver, a stale one or a replay uses up that sender's limit
 * (lanyard.rate_limits).
 *
 * @internal
 */
final readonly class SignalController
{
    /** The most of a request body read: a SET is a few kilobytes. */
    public const int MAX_BYTES = 16384;

    /** The limits a minute when lanyard.rate_limits doesn't set them (a published config without the key). */
    private const array LIMITS = ['signals_per_address_per_minute' => 120, 'signals_per_sender_per_minute' => 60];

    public function __construct(
        private ReceivedSignals $signals,
        private RateLimiter $limiter,
        private Repository $config,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tooMany = $this->throttle('lanyard-signals|'.$request->ip(), 'signals_per_address_per_minute');

        if ($tooMany !== null) {
            return $tooMany;
        }

        try {
            [$sender, $claims] = $this->signals->verify($this->set($request));
            $signal = $this->signals->check($sender, $claims);

            if ($signal !== null) {
                $tooMany = $this->throttle('lanyard-signals-sender|'.$sender->id, 'signals_per_sender_per_minute');

                if ($tooMany !== null) {
                    return $tooMany;
                }

                $this->signals->receive($sender, $signal);
            }
        } catch (SignalRefused $refused) {
            return $refused->retryAfter === null
                ? $this->error(400, $refused->err, $refused->getMessage())
                : $this->error(503, $refused->err, $refused->getMessage(), ['Retry-After' => $refused->retryAfter]);
        }

        return $this->responses->noContent(202);
    }

    /** @throws SignalRefused */
    private function set(Request $request): string
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

        if ($type !== 'application/secevent+jwt') {
            throw new SignalRefused('invalid_request', 'Send the SET as application/secevent+jwt (RFC 8935 section 2).');
        }

        $body = stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);

        if (! is_string($body) || strlen($body) > self::MAX_BYTES) {
            throw new SignalRefused('invalid_request', 'A SET sent here is at most '.self::MAX_BYTES.' bytes.');
        }

        return trim($body);
    }

    /** Counts the request against the key: a 429 when it's over its limit, else null. */
    private function throttle(string $key, string $limit): ?JsonResponse
    {
        if ($this->limiter->tooManyAttempts($key, (int) $this->config->get("lanyard.rate_limits.{$limit}", self::LIMITS[$limit]))) {
            $seconds = $this->limiter->availableIn($key);

            return $this->error(429, 'invalid_request', "Too many requests: try again in {$seconds} seconds.", ['Retry-After' => $seconds]);
        }

        $this->limiter->hit($key);

        return null;
    }

    /** @param  array<string, string|int>  $headers */
    private function error(int $status, string $err, string $description, array $headers = []): JsonResponse
    {
        return $this->responses->json(['err' => $err, 'description' => $description], $status, ['Content-Language' => 'en', ...$headers]);
    }
}
