<?php

namespace Lanyard\Security;

use Closure;

/**
 * Whether URLs that codes, tokens or people are sent to have to be https,
 * and the IdP's own requests have to reach public addresses: everywhere
 * but the local and testing environments. Asked on every call, since a test
 * can switch the environment (detectEnvironment()), which config('app.env')
 * wouldn't follow; LanyardServiceProvider gives it the application's answer.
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
}
