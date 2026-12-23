<?php

namespace Lanyard\Connect;

use Closure;

/**
 * Whether the provider's issuer and every endpoint it publishes have to be
 * https: everywhere but the local and testing environments. Asked on every
 * call, since a test can switch the environment (detectEnvironment()),
 * which config('app.env') wouldn't follow; ConnectServiceProvider gives it
 * the application's answer.
 *
 * @internal
 */
final readonly class HttpsRequirement
{
    /** @param  Closure(): bool  $applies */
    public function __construct(private Closure $applies) {}

    public function applies(): bool
    {
        return ($this->applies)();
    }

    /** Whether this URL may be used: https, or anything while the requirement doesn't apply. */
    public function allows(string $url): bool
    {
        return ! $this->applies() || strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }
}
