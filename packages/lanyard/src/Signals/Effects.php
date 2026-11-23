<?php

namespace Lanyard\Signals;

use Lanyard\Contracts\HostSessions;
use Lanyard\OAuth\Revocations;

/**
 * What a received security event does, by its type (handoff 4, assumed
 * choice 31): a compromised credential, a disabled account or a revoked
 * session signs the person out everywhere, their host sessions (which ends
 * their IdP sessions and tells every app), then every code and token of
 * theirs, chains whole. A revoked session is person-wide even when its
 * subject names one session: Lanyard can't end a single host session, and
 * over-revoking is the safe side. A verification event is acknowledged;
 * any other type a sender may send has no effect.
 */
final readonly class Effects
{
    public const string CREDENTIAL_COMPROMISE = 'https://schemas.openid.net/secevent/risc/event-type/credential-compromise';

    public const string ACCOUNT_DISABLED = 'https://schemas.openid.net/secevent/risc/event-type/account-disabled';

    public const string SESSION_REVOKED = 'https://schemas.openid.net/secevent/caep/event-type/session-revoked';

    public const string VERIFICATION = 'https://schemas.openid.net/secevent/ssf/event-type/verification';

    private const string SIGNS_OUT = 'signs the person out everywhere: their host sessions, IdP sessions and tokens';

    /** Each type with an effect, and what it does, in the words lanyard:signal-sender prints. */
    private const array EFFECTS = [
        self::CREDENTIAL_COMPROMISE => self::SIGNS_OUT,
        self::ACCOUNT_DISABLED => self::SIGNS_OUT,
        self::SESSION_REVOKED => self::SIGNS_OUT,
        self::VERIFICATION => 'acknowledged: it checks the stream, and touches nobody',
    ];

    public function __construct(private HostSessions $host, private Revocations $revocations) {}

    /** What an event of this type does, for an operator. */
    public function describe(string $type): string
    {
        return self::EFFECTS[$type] ?? 'accepted, with no effect';
    }

    /** Whether an event of this type signs the person it names out everywhere. */
    public function signsOut(string $type): bool
    {
        return (self::EFFECTS[$type] ?? null) === self::SIGNS_OUT;
    }

    /** The effect of an accepted event of this type on the person it names: nothing for a type that doesn't sign out. */
    public function apply(string $type, string $userId): void
    {
        if (! $this->signsOut($type)) {
            return;
        }

        $this->host->signOutEverywhere($userId);
        $this->revocations->ofPerson($userId);
    }
}
