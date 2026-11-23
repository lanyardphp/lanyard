<?php

namespace Lanyard\Sessions;

use SensitiveParameter;

/**
 * One of the host's sign-in sessions. The handle may be a secret (a
 * registry ID that a "remember me" cookie carries, say), so Lanyard stores
 * only its hash and an encrypted copy, and never puts it in an event or a
 * queued job.
 */
final readonly class HostSession
{
    public function __construct(
        #[SensitiveParameter] public string $handle,
        public int $authenticatedAt,
    ) {}
}
