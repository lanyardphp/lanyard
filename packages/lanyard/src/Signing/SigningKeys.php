<?php

namespace Lanyard\Signing;

use DateInterval;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Lanyard\Events\ProviderChanged;
use Lanyard\Http\Controllers\JwksController;
use Lanyard\Models\SigningKey;
use Lanyard\Security\Secrets;
use Lanyard\Support\UtcDateTime;
use Psr\Clock\ClockInterface;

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

    /** @internal the container builds it */
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ClockInterface $clock,
        private readonly Repository $config,
        private readonly Secrets $secrets,
        private readonly Dispatcher $events,
    ) {}

    /** @throws NoCurrentSigningKey before the first rotation */
    public function current(): SigningKey
    {
        return SigningKey::query()->where('state', SigningKeyState::Current)->first()
            ?? throw new NoCurrentSigningKey('There is no current signing key: run php artisan lanyard:keys:rotate.');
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
     *
     * @param  string|null  $actorId  who rotated them: a person's ID, or null for an operator, the host's code or the schedule
     */
    public function rotate(?string $actorId = null): void
    {
        $this->db->transaction(function () use ($actorId) {
            $this->events->dispatch(new ProviderChanged(ProviderChanged::SIGNING_KEY_ROTATED, null, $actorId, $this->promote()));
        });
    }

    /**
     * rotate(), once the next key has been in the JWKS for as long as
     * relying parties may cache it (JwksController::MAX_AGE_SECONDS): until
     * then, those that don't fetch it again for a kid they don't know would
     * reject what it signs. What the schedule and the console run. The next
     * key is read under the rotation's lock, so of two rotations at once the
     * second sees the next key the first made.
     *
     * @param  string|null  $actorId  as for rotate()
     *
     * @throws RotationTooSoon
     */
    public function rotateUnlessTooSoon(?string $actorId = null): void
    {
        $this->db->transaction(function () use ($actorId) {
            $this->events->dispatch(new ProviderChanged(ProviderChanged::SIGNING_KEY_ROTATED, null, $actorId, $this->promote(unlessTooSoon: true)));
        });
    }

    /**
     * rotate()'s keys, in the caller's transaction.
     *
     * @return array{kid: string, retired_kid: string|null, next_kid: string} the key now current, the one it retired (none the first time) and the new next one
     *
     * @throws RotationTooSoon
     */
    private function promote(bool $unlessTooSoon = false): array
    {
        $now = $this->clock->now();
        $current = SigningKey::query()->where('state', SigningKeyState::Current)->lockForUpdate()->first();
        $promoted = SigningKey::query()->where('state', SigningKeyState::Next)->lockForUpdate()->first();
        $nextPublishedAt = $promoted?->created_at->toImmutable();

        if ($unlessTooSoon && $nextPublishedAt?->addSeconds(JwksController::MAX_AGE_SECONDS)->isAfter($now)) {
            throw new RotationTooSoon($nextPublishedAt, JwksController::MAX_AGE_SECONDS);
        }

        $promoted ??= SigningKey::generate($this->secrets);
        $next = SigningKey::generate($this->secrets);

        $current?->forceFill(['state' => SigningKeyState::Retired, 'retired_at' => $now])->save();
        $promoted->forceFill(['state' => SigningKeyState::Current])->save();
        $next->save();

        SigningKey::query()
            ->where('state', SigningKeyState::Retired)
            ->where('retired_at', '<', UtcDateTime::of($now->sub(new DateInterval('PT'.$this->retentionHours().'H'))))
            ->delete();

        SigningKey::query()->each(fn (SigningKey $key) => $key->encryptAgain($this->secrets));

        return ['kid' => $promoted->kid, 'retired_kid' => $current?->kid, 'next_kid' => $next->kid];
    }

    /**
     * Drops a key at once, for a private key that may have leaked: gone from
     * the JWKS, so nothing it signed is accepted here any more (an
     * id_token_hint included), and from the database, so nothing signs with
     * it again. A current key is replaced as a rotation would (the next one,
     * already published, takes over), and a current or next key gets a new
     * next one in its place. SETs it signed that are still waiting go out
     * signed again with the current key (Tokens::withPublishedKeys()). One
     * change, so revoking the current key isn't a rotation too.
     *
     * @param  string|null  $actorId  who revoked it: a person's ID, or null for an operator or the host's code
     */
    public function revoke(string $kid, ?string $actorId = null): void
    {
        $this->db->transaction(function () use ($kid, $actorId) {
            $revoked = SigningKey::query()->lockForUpdate()->find($kid)
                ?? throw new InvalidArgumentException("No signing key has kid {$kid}.");

            $revoked->delete();
            $details = ['kid' => $kid, 'state' => $revoked->state->value];

            if ($revoked->state === SigningKeyState::Current) {
                $kids = $this->promote();
                $details += ['promoted_kid' => $kids['kid'], 'next_kid' => $kids['next_kid']];
            } elseif ($revoked->state === SigningKeyState::Next) {
                $next = SigningKey::generate($this->secrets);
                $next->save();
                $details['next_kid'] = $next->kid;
            }

            $this->events->dispatch(new ProviderChanged(ProviderChanged::SIGNING_KEY_REVOKED, null, $actorId, $details));
        });
    }

    private function retentionHours(): int
    {
        return max(self::MINIMUM_RETENTION_HOURS, (int) $this->config->get('lanyard.signing_keys.retired_retention_hours'));
    }
}
