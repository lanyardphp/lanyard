<?php

namespace Lanyard\Signing;

use RuntimeException;

/**
 * SigningKeys::current() before the first rotation (lanyard:keys:rotate):
 * there is no key to sign with yet.
 */
final class NoCurrentSigningKey extends RuntimeException {}
