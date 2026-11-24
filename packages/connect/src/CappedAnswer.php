<?php

namespace Lanyard\Connect;

use Closure;
use GuzzleHttp\Psr7\Utils;

/**
 * One call to the provider whose answer is read at most $maxBytes as sent,
 * and never inflated, so a small compressed answer can't grow past it
 * either (as core's CappedAnswer). On every Guzzle the package allows:
 * Guzzle 8 stops the transfer once the progress callback answers true, as
 * soon as the answer announces or reaches more; Guzzle 7 ignores that
 * answer, so the body is written to a CappedSink that takes no more than
 * the limit, and curl stops at the short write. Either way the call fails
 * (a ConnectionException, or a RequestException for an error status), and
 * $onOver is called once. One per request: the sink holds that answer's
 * body. Under Http::fake() Laravel's sink stub fwrite()s a faked answer to
 * the sink, which isn't a resource: the TypeError is swallowed in a
 * promise nobody waits on, and the faked response comes back unaffected.
 *
 * @internal
 */
final class CappedAnswer
{
    private bool $over = false;

    /** @param  Closure(): void  $onOver */
    public function __construct(private readonly int $maxBytes, private readonly Closure $onOver) {}

    /** @return array<string, mixed> Guzzle request options */
    public function options(): array
    {
        return [
            'decode_content' => false,
            'progress' => function (int $expected, int $received): bool {
                $over = $expected > $this->maxBytes || $received > $this->maxBytes;

                if ($over) {
                    $this->over();
                }

                return $over;
            },
            'sink' => new CappedSink(Utils::streamFor(Utils::tryFopen('php://temp', 'w+')), $this->maxBytes, $this->over(...)),
        ];
    }

    private function over(): void
    {
        if (! $this->over) {
            $this->over = true;
            ($this->onOver)();
        }
    }
}
