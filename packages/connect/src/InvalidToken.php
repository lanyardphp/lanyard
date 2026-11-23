<?php

namespace Lanyard\Connect;

use RuntimeException;

/** A token from the provider that failed validation. The message says why. */
class InvalidToken extends RuntimeException {}
