<?php

namespace Lanyard\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Laravel\Assurance\Verification;
use stdClass;

/**
 * A host session's row, as LaravelSessions reads it: never the handle, only its hash.
 *
 * @internal
 */
final readonly class HostSessionRecord
{
    /** @param  list<Verification>  $proofs  what the host recorded beyond the password */
    public function __construct(
        public string $handleHash,
        public string $userId,
        public int $signedInAt,
        public int $lastSeenAt,
        public ?int $passwordVerifiedAt,
        public array $proofs,
    ) {}

    public static function from(stdClass $row): self
    {
        /** @var list<array{method: string, categories: list<string>, phishing_resistant: bool, device_bound: bool, attested: bool, at: int}> $proofs */
        $proofs = json_decode((string) ($row->proofs ?? '[]'), true, flags: JSON_THROW_ON_ERROR);

        return new self(
            handleHash: (string) $row->handle_hash,
            userId: (string) $row->user_id,
            signedInAt: (int) $row->signed_in_at,
            lastSeenAt: (int) $row->last_seen_at,
            passwordVerifiedAt: $row->password_verified_at === null ? null : (int) $row->password_verified_at,
            proofs: array_map(Verification::fromArray(...), $proofs),
        );
    }

    /** Whether it's this person's: the guard's user can change without a sign in (Auth::setUser(), onceUsingId(), an impersonation package). */
    public function isOf(Authenticatable $user): bool
    {
        return $this->userId === (string) $user->getAuthIdentifier();
    }

    /**
     * Everything proved in it: the password, when it was last proved (the
     * sign in itself, or a confirmation since), and what the host recorded.
     *
     * @return list<Verification>
     */
    public function verifications(): array
    {
        if ($this->passwordVerifiedAt === null) {
            return $this->proofs;
        }

        return [new Verification(Proof::password(), $this->passwordVerifiedAt), ...$this->proofs];
    }
}
