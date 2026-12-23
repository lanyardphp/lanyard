<?php

namespace Lanyard\Tests\Fixtures\Internals;

/** A public exception on an internal one: catching it is catching that. */
final class ShownFailure extends HiddenFailure {}
