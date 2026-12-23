<?php

namespace Lanyard\Security;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * One request of the IdP's own whose answer is read at most $maxBytes as
 * sent, and never inflated, so a small compressed answer can't grow past
 * it either. On every Guzzle the packages allow: Guzzle 8 stops the
 * transfer once the progress callback answers true, as soon as the answer
 * announces or reaches more; Guzzle 7 ignores that answer, so the body is
 * written to a CappedSink that takes no more than the limit, and curl
 * stops at the short write. Either way the request fails (a
 * ConnectionException, or a RequestException for an error status) and
 * isOver() says why. One per request: the sink holds that answer's body.
 * A caller that acts on such an answer's status and headers alone takes
 * them from stoppedWithoutBody(); the part of the body that was read is no more
 * the answer than the rest, so it's left out.
 * Under Http::fake() Laravel's sink stub fwrite()s a faked answer to the
 * sink, which isn't a resource: the TypeError is swallowed in a promise
 * nobody waits on, and the faked response comes back unaffected.
 *
 * @internal
 */
final class CappedAnswer
{
    private bool $over = false;

    /** The answer's status and headers, once they came. */
    private ?ResponseInterface $headers = null;

    public function __construct(private readonly int $maxBytes) {}

    /** @return array<string, mixed> Guzzle request options */
    public function options(): array
    {
        return [
            'decode_content' => false,
            'progress' => function (int $expected, int $received): bool {
                $over = $expected > $this->maxBytes || $received > $this->maxBytes;
                $this->over = $this->over || $over;

                return $over;
            },
            'sink' => new CappedSink(Utils::streamFor(Utils::tryFopen('php://temp', 'w+')), $this->maxBytes, function (): void {
                $this->over = true;
            }),
            'on_headers' => function (ResponseInterface $answer): void {
                $this->headers = $answer;
            },
        ];
    }

    /** Whether the answer announced or reached more than the limit, so its read was stopped. */
    public function isOver(): bool
    {
        return $this->over;
    }

    /**
     * The answer as its status and headers alone, with an empty body, when
     * its read was stopped for being over the limit after they came. Null
     * when it wasn't stopped (read it as usual) or was stopped before its
     * headers came (there's no answer to act on).
     */
    public function stoppedWithoutBody(): ?Response
    {
        return $this->over && $this->headers !== null ? new Response($this->headers->withBody(Utils::streamFor(''))) : null;
    }
}
