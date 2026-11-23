<?php

namespace Lanyard\Signing;

/** Where a signing key is in its life. Every state is published in the JWKS. */
enum SigningKeyState: string
{
    /** Published ahead of time, so relying parties already have it when it takes over. */
    case Next = 'next';

    /** Signs every new ID and logout token. */
    case Current = 'current';

    /** Signs nothing new; kept while something it signed may still be checked. */
    case Retired = 'retired';
}
