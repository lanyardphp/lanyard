<?php

namespace Lanyard\Signing;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\HttpsUrl;
use Lanyard\Security\Secrets;
use Lcobucci\JWT\Builder;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder as TokenBuilder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * The JWTs this IdP signs besides access tokens: ID tokens, back-channel
 * logout tokens and security event tokens (RS256 with the current signing
 * key, its kid in the header, a jti of their own: one per ID token, one per
 * logout or SSF delivery), and reading an id_token_hint back.
 *
 * @internal
 */
class Tokens
{
    public const string BACKCHANNEL_LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    public function __construct(
        private readonly SigningKeys $keys,
        private readonly Repository $config,
        private readonly ClockInterface $clock,
        private readonly HttpsRequirement $https,
        private readonly Secrets $secrets,
    ) {}

    /** @return non-empty-string */
    public function issuer(): string
    {
        $issuer = self::filled((string) $this->config->get('lanyard.issuer'), 'the issuer (LANYARD_ISSUER or APP_URL)');

        if ($this->https->applies() && ! HttpsUrl::isHttps($issuer)) {
            throw new \RuntimeException("The issuer (LANYARD_ISSUER or APP_URL) has to be an https URL outside local and testing, not {$issuer}.");
        }

        return $issuer;
    }

    /**
     * @param  array<non-empty-string, mixed>  $claims  the person's claims asked for in the ID token (UserClaims::release())
     * @param  array{nonce?: string|null, acr: string, amr: list<string>, auth_time: int}  $context
     */
    public function idToken(string $clientId, string $sub, string $sid, array $claims, array $context): string
    {
        $builder = $this->builder(Str::uuid()->toString())
            ->permittedFor(self::filled($clientId, 'client_id'))
            ->relatedTo(self::filled($sub, 'sub'))
            ->expiresAt($this->secondsFromNow('lanyard.id_token_ttl'))
            ->withClaim('auth_time', $context['auth_time'])
            ->withClaim('acr', $context['acr'])
            ->withClaim('amr', $context['amr'])
            ->withClaim('sid', $sid)
            ->withClaim('azp', $clientId);

        if (($context['nonce'] ?? null) !== null) {
            $builder = $builder->withClaim('nonce', $context['nonce']);
        }

        foreach ($claims as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }

        return $this->sign($builder);
    }

    /**
     * OIDC Back-Channel Logout 1.0, 2.4. The jti is the delivery's, the same
     * on every attempt at it (Lanyard\SecurityEvents\LogoutDeliveries).
     */
    public function logoutToken(string $clientId, string $sub, string $sid, string $jti): string
    {
        return $this->sign($this->builder(self::filled($jti, 'jti'))
            ->withHeader('typ', 'logout+jwt')
            ->permittedFor(self::filled($clientId, 'client_id'))
            ->relatedTo(self::filled($sub, 'sub'))
            ->expiresAt($this->secondsFromNow('lanyard.logout_token_ttl'))
            ->withClaim('sid', $sid)
            ->withClaim('events', [self::BACKCHANNEL_LOGOUT_EVENT => new \stdClass]));
    }

    /**
     * A security event token (RFC 8417) for one SSF delivery, signed once
     * and sent as these bytes on every attempt: for one receiver, one event,
     * the subject in sub_id, and neither sub nor exp (SSF 1.0 section 4.1).
     *
     * @param  array<string, mixed>  $subject  the sub_id (RFC 9493)
     * @param  array<string, mixed>  $event  the event's own claims
     */
    public function securityEventToken(string $clientId, string $jti, string $txn, array $subject, string $eventType, array $event): string
    {
        return $this->sign($this->builder(self::filled($jti, 'jti'))
            ->withHeader('typ', 'secevent+jwt')
            ->permittedFor(self::filled($clientId, 'client_id'))
            ->withClaim('txn', self::filled($txn, 'txn'))
            ->withClaim('sub_id', $subject)
            ->withClaim('events', [self::filled($eventType, 'an event type') => $event === [] ? new \stdClass : $event]));
    }

    /**
     * Stored SETs as they can be sent now: each as it was signed while that
     * key is published, or, once the key was revoked (SigningKeys::revoke()),
     * its claims as they were (jti, iat and txn too) signed again with the
     * current key, so a receiver that fetched the JWKS since can check it.
     * RS256 signs the same bytes the same way, so every retry still sends
     * one SET.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $sets
     * @return array<TKey, string>
     */
    public function withPublishedKeys(array $sets): array
    {
        $published = $this->keys->published();
        $jose = new JoseEncoder;

        return array_map(function (string $set) use ($published, $jose) {
            [$header, $claims] = explode('.', $set);
            $header = json_decode($jose->base64UrlDecode($header), true);

            if (! is_array($header) || $published->has($header['kid'] ?? '')) {
                return $set;
            }

            $key = $this->keys->current();
            $input = $jose->base64UrlEncode($jose->jsonEncode([...$header, 'kid' => $key->kid])).'.'.$claims;

            return $input.'.'.$jose->base64UrlEncode((new Sha256)->sign($input, InMemory::plainText($key->privateKey($this->secrets))));
        }, $sets);
    }

    /**
     * The claims of an ID token we signed with any published key, expired
     * or not (an id_token_hint usually is). Null for anything else.
     *
     * @return array<string, mixed>|null
     */
    public function readHint(string $jwt): ?array
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $token = (new Parser(new JoseEncoder))->parse($jwt);

            if (! $token instanceof UnencryptedToken || $token->headers()->get('alg') !== 'RS256' || $token->headers()->has('typ') && $token->headers()->get('typ') !== 'JWT') {
                return null;
            }

            $kid = $token->headers()->get('kid');
            $key = is_string($kid) ? $this->keys->published()->get($kid) : null;

            if ($key === null) {
                return null;
            }

            $valid = (new Validator)->validate($token,
                new SignedWith(new Sha256, InMemory::plainText($key->public_key)),
                new IssuedBy($this->issuer()),
            );

            return $valid ? $token->claims()->all() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  non-empty-string  $jti */
    private function builder(string $jti): Builder
    {
        return TokenBuilder::new(new JoseEncoder, ChainedFormatter::withUnixTimestampDates())
            ->issuedBy($this->issuer())
            ->identifiedBy($jti)
            ->issuedAt($this->now());
    }

    /**
     * On the injected clock: Carbon's, which the host's auth_time is read on
     * too, so the two agree whenever a host fakes the time (travel() in its
     * tests, say), unless the host binds a clock of its own.
     */
    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /** As many seconds from now as the config key says. */
    private function secondsFromNow(string $configKey): DateTimeImmutable
    {
        return $this->now()->add(new DateInterval('PT'.(int) $this->config->get($configKey).'S'));
    }

    /**
     * @return non-empty-string
     */
    private static function filled(string $value, string $what): string
    {
        if ($value === '') {
            throw new \RuntimeException("Can't sign a token without {$what}.");
        }

        return $value;
    }

    private function sign(Builder $builder): string
    {
        $key = $this->keys->current();

        return $builder->withHeader('kid', $key->kid)
            ->getToken(new Sha256, InMemory::plainText($key->privateKey($this->secrets)))
            ->toString();
    }
}
