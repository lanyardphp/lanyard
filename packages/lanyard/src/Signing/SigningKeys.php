<?php

namespace Lanyard\Signing;

use DateInterval;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Lanyard\Models\SigningKey;
use Lanyard\Security\Secrets;
use Lanyard\Support\UtcDateTime;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * Lanyard's own signing keys, for ID and logout tokens. Never Passport's
 * oauth-*.key files, which are never read or written: a host app's Passport
 * signs its own JWTs with those.
 *
 * The current key signs. The next one is published ahead of time, so
 * relying parties that cache the JWKS already have it when it takes over.
 * Retired keys stay published for as long as something they signed may
 * still be checked: an ID token sent back as id_token_hint, or a security
 * event token, which is signed once and retried for hours.
 */
class SigningKeys
{
    /**
     * The longest delivery window (a security event token is retried for up
     * to 3 hours) plus the 24 hours a receiver accepts it for afterwards.
     */
    private const int MINIMUM_RETENTION_HOURS = 3 + 24;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ClockInterface $clock,
        private readonly Repository $config,
        private readonly Secrets $secrets,
    ) {}

    public function current(): SigningKey
    {
        return SigningKey::query()->where('state', SigningKeyState::Current)->first()
            ?? throw new RuntimeException('There is no current signing key: run php artisan lanyard:keys:rotate.');
    }

    /**
     * Every key in the JWKS by kid: the current one first, then the next,
     * then the retired ones, newest first.
     *
     * @return Collection<string, SigningKey>
     */
    public function published(): Collection
    {
        return SigningKey::query()->latest()->get()
            ->sortBy(fn (SigningKey $key) => match ($key->state) {
                SigningKeyState::Current => 0,
                SigningKeyState::Next => 1,
                SigningKeyState::Retired => 2,
            })
            ->keyBy('kid');
    }

    /**
     * Next becomes current, current is retired, and a new next is made (the
     * first time: a current and a next). Retired keys past the retention are
     * dropped, and the rest are encrypted again with the current OIDC
     * secret, so an earlier secret can be removed afterwards.
     */
    public function rotate(): void
    {
        $this->db->transaction(function () {
            $now = $this->clock->now();
            $current = SigningKey::query()->where('state', SigningKeyState::Current)->lockForUpdate()->first();
            $next = SigningKey::query()->where('state', SigningKeyState::Next)->lockForUpdate()->first();

            $current?->forceFill(['state' => SigningKeyState::Retired, 'retired_at' => $now])->save();
            ($next ?? SigningKey::generate($this->secrets))->forceFill(['state' => SigningKeyState::Current])->save();
            SigningKey::generate($this->secrets)->save();

            SigningKey::query()
                ->where('state', SigningKeyState::Retired)
                ->where('retired_at', '<', UtcDateTime::of($now->sub(new DateInterval('PT'.$this->retentionHours().'H'))))
                ->delete();

            SigningKey::query()->each(fn (SigningKey $key) => $key->encryptAgain($this->secrets));
        });
    }

    /**
     * Drops a key at once, for a private key that may have leaked: gone from
     * the JWKS, so nothing it signed is accepted here any more (an
     * id_token_hint included), and from the database, so nothing signs with
     * it again. A current key is replaced as a rotation would (the next one,
     * already published, takes over), and a current or next key gets a new
     * next one in its place. SETs it signed that are still waiting go out
     * signed again with the current key (Tokens::withPublishedKeys()).
     */
    public function revoke(string $kid): void
    {
        $this->db->transaction(function () use ($kid) {
            $revoked = SigningKey::query()->lockForUpdate()->find($kid)
                ?? throw new InvalidArgumentException("No signing key has kid {$kid}.");

            $revoked->delete();

            match ($revoked->state) {
                SigningKeyState::Current => $this->rotate(),
                SigningKeyState::Next => SigningKey::generate($this->secrets)->save(),
                SigningKeyState::Retired => null,
            };
        });
    }

    private function retentionHours(): int
    {
        return max(self::MINIMUM_RETENTION_HOURS, (int) $this->config->get('lanyard.signing_keys.retired_retention_hours'));
    }
}
