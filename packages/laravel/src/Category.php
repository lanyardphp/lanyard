<?php

namespace Lanyard\Laravel;

/**
 * The kind of evidence a proof gives, as Keyring counts factors (NIST SP
 * 800-63B-4): two proofs are two factors only when their categories differ.
 */
enum Category: string
{
    /** Something the person knows, like a password. */
    case Knowledge = 'knowledge';

    /** Something the person has, like an authenticator app, a recovery code or a security key. */
    case Possession = 'possession';

    /** Something the person is, like the fingerprint a passkey checked. */
    case Inherence = 'inherence';
}
