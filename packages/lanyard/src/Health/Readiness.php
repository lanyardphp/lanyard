<?php

namespace Lanyard\Health;

use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Lanyard\Security\Secrets;
use Lanyard\Signing\SigningKeys;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Whether this node can sign people in, for a load balancer's readiness
 * probe: the database answers a select, the cache stores and returns a key
 * (rate limits and scheduled work on one server depend on it) and there is
 * a current signing key this node can decrypt (so it has LANYARD_SECRETS).
 * Any of them failing makes it not ready. The scheduler's heartbeat, which
 * lanyard:sweep leaves each run, is reported as ok or late without deciding
 * it, so one stuck scheduler doesn't take every node out. The body names
 * each check's state and nothing else: no versions, no error text.
 */
final class Readiness
{
    private const string HEARTBEAT_KEY = 'lanyard:sweep:heartbeat';

    /** Five missed sweeps (one a minute). */
    private const int LATE_AFTER_SECONDS = 300;

    /** @internal the container builds it */
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Caches $caches,
        private readonly SigningKeys $signingKeys,
        private readonly Secrets $secrets,
        private readonly ClockInterface $clock,
    ) {}

    /** 200 when ready, else 503, with the status and each check's state. */
    public function response(): JsonResponse
    {
        $checks = [
            'database' => $this->passes(fn () => $this->db->connection()->select('select 1')),
            'cache' => $this->passes($this->cacheRoundTrip(...)),
            'signing_key' => $this->passes(fn () => $this->signingKeys->current()->privateKey($this->secrets)),
        ];
        $ready = ! in_array('failing', $checks, true);

        return new JsonResponse(
            ['status' => $ready ? 'ready' : 'not_ready', 'checks' => [...$checks, 'scheduler' => $this->scheduler()]],
            $ready ? 200 : 503,
        );
    }

    /** lanyard:sweep's mark that the scheduler ran it. */
    public function heartbeat(): void
    {
        $this->caches->store()->forever(self::HEARTBEAT_KEY, $this->clock->now()->getTimestamp());
    }

    /** @return 'ok'|'failing' */
    private function passes(callable $check): string
    {
        try {
            return $check() === false ? 'failing' : 'ok';
        } catch (Throwable) {
            return 'failing';
        }
    }

    /** A key of its own each time, so probes on several nodes never read each other's, removed again so none pile up in a database store. */
    private function cacheRoundTrip(): bool
    {
        $cache = $this->caches->store();
        $key = 'lanyard:ready:'.bin2hex(random_bytes(8));

        $cache->put($key, $key, 10);
        $returned = $cache->get($key) === $key;
        $cache->forget($key);

        return $returned;
    }

    /** @return 'ok'|'late' */
    private function scheduler(): string
    {
        try {
            $at = $this->caches->store()->get(self::HEARTBEAT_KEY);
        } catch (Throwable) {
            return 'late';
        }

        // The Redis store keeps a number unserialized, so it comes back a string.
        return is_numeric($at) && $this->clock->now()->getTimestamp() - (int) $at <= self::LATE_AFTER_SECONDS ? 'ok' : 'late';
    }
}
