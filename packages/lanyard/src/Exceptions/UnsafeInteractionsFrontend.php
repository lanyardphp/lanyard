<?php

namespace Lanyard\Exceptions;

use LogicException;

/** lanyard.interactions.frontend names something other than a path on this site, which a browser would be sent to with a handle. */
final class UnsafeInteractionsFrontend extends LogicException
{
    public static function for(mixed $frontend): self
    {
        return new self(
            'lanyard.interactions.frontend is '.json_encode($frontend, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).', which isn\'t a path on this site. '
            .'Set it to the path your frontend serves the interaction pages under, starting with a single / and without a query (such as /interaction), '
            .'or to null for Lanyard\'s own pages.',
        );
    }
}
