<?php

namespace Lanyard\Signals;

use RuntimeException;

/**
 * A sender's JWKS that can't be used, fetched or given inline: why, in words an operator can act on.
 *
 * @internal
 */
final class UnusableJwks extends RuntimeException {}
