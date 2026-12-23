<?php

namespace Lanyard\Signals;

use RuntimeException;

/**
 * A sender's keys at its JWKS URI can't be had right now (a failed fetch, or one under way), which says nothing about its SETs: they're refused only for now.
 *
 * @internal
 */
final class JwksUnavailable extends RuntimeException {}
