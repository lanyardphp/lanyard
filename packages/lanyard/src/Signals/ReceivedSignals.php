<?php

namespace Lanyard\Signals;

use DateInterval;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Lanyard\Contracts\People;
use Lanyard\Events\SignalReceived;
use Lanyard\Models\SignalSender;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Security event tokens pushed to the IdP (RFC 8935), checked in this order:
 * verify() finds the registered sender and checks its signature, check() the
 * rest, the sender's rights and whether it is new, and receive() has the
 * effect. Nothing about the SET is
 * trusted before its signature checks out but the iss that picks the key.
 *
 * A sender names a person one way: an app sender by iss_sub, with our
 * issuer and the sub its client knows them by; a vendor sender allowed
 * email subjects by email, as People::findByLogin() finds it; either inside
 * a complex subject's user member. A subject naming nobody Lanyard knows
 * is accepted and does nothing, so the endpoint can't tell who exists.
 *
 * Each jti is kept per sender's issuer while a SET with its iat would still
 * be accepted: a replay is accepted and does nothing again. An accepted SET
 * is a signal.received security event (SecurityEvents::signalReceived()).
 *
 * @internal
 */
final readonly class ReceivedSignals
{
    /** How long, in seconds, a SET is accepted after its iat, unless lanyard.signals.max_age says otherwise (24 hours, as connect's receiver keeps). */
    public const int MAX_AGE = 86400;

    /** How far ahead of the IdP's clock, in seconds, a sender's iat may be. */
    public const int LEEWAY = 30;

    /** RFC 8417 section 2.3, with or without RFC 7515's application/ prefix. */
    private const array TYPES = ['secevent+jwt', 'application/secevent+jwt'];

    /** The algorithms SenderKeys gives keys for; never none or an HMAC. */
    private const array ALGORITHMS = ['RS256', 'ES256'];

    public function __construct(
        private SenderKeys $keys,
        private Effects $effects,
        private SecurityEvents $securityEvents,
        private Subjects $subjects,
        private People $people,
        private Tokens $tokens,
        private DatabaseManager $db,
        private Tables $tables,
        private Dispatcher $events,
        private Repository $config,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Steps 1 to 4: a registered iss whose client, for an app sender, isn't
     * revoked; a SET's typ; RS256 or ES256; the signature, with the
     * sender's key.
     *
     * @return array{SignalSender, array<string, mixed>} the sender, and the SET's claims
     *
     * @throws SignalRefused
     */
    public function verify(string $set): array
    {
        $segments = explode('.', $set);
        $header = self::object($segments[0]);
        $claims = self::object($segments[1] ?? '');

        if (count($segments) !== 3 || $header === null || $claims === null) {
            throw new SignalRefused('invalid_request', 'A SET is a signed JWT: a JSON header and claims and a signature (RFC 8417).');
        }

        foreach (['iat', 'nbf', 'exp'] as $time) {
            if (isset($claims[$time]) && ! is_numeric($claims[$time])) {
                throw new SignalRefused('invalid_request', "The SET's {$time} is a number of seconds (RFC 7519 section 2).");
            }
        }

        $sender = is_string($claims['iss'] ?? null) ? SignalSender::query()->with('client')->firstWhere('issuer', $claims['iss']) : null;

        if ($sender === null || $sender->client?->revoked) {
            throw new SignalRefused('invalid_issuer', 'The SET\'s iss is no signal sender registered here.');
        }

        if (! in_array(strtolower(is_string($header['typ'] ?? null) ? $header['typ'] : ''), self::TYPES, true)) {
            throw new SignalRefused('invalid_request', 'A SET\'s typ is secevent+jwt (RFC 8417 section 2.3).');
        }

        if (! in_array($header['alg'] ?? null, self::ALGORITHMS, true)) {
            throw new SignalRefused('invalid_key', 'A SET is signed with RS256 or ES256.');
        }

        $kid = $header['kid'] ?? null;

        try {
            $key = $kid === null || is_string($kid) ? $this->keys->find($sender, $kid) : null;
        } catch (JwksUnavailable $unavailable) {
            $this->log->warning('A signal sender\'s keys can\'t be had right now, so its SETs are refused for now.', ['issuer' => $sender->issuer, 'reason' => $unavailable->getMessage()]);

            throw new SignalRefused('temporarily_unavailable', 'The sender\'s keys can\'t be had right now: send the SET again later.', SenderKeys::FETCH_EVERY);
        } catch (UnusableJwks $unusable) {
            $this->log->warning('A signal sender\'s keys can\'t be used, so its SETs are refused.', ['issuer' => $sender->issuer, 'reason' => $unusable->getMessage()]);

            throw new SignalRefused('invalid_key', 'The sender\'s keys can\'t be used.');
        }

        if ($key === null) {
            throw new SignalRefused('invalid_key', $kid === null ? 'The SET names no kid, and the sender has more than one key.' : 'The sender has no key with the SET\'s kid.');
        }

        try {
            JWT::decode($set, $key);
        } catch (BeforeValidException|ExpiredException) {
            // Thrown only once the signature checks out; the times are
            // receive()'s, on the IdP's clock.
        } catch (Throwable) {
            throw new SignalRefused('invalid_key', 'The SET\'s signature doesn\'t verify with the sender\'s key.');
        }

        return [$sender, $claims];
    }

    /**
     * Steps 5 to 9: aud our issuer; iat within max_age and at most LEEWAY
     * ahead; a jti; no sub or exp; exactly one event. Then a type on the
     * sender's list and, for a type that signs out, a subject it may use.
     * Null for a jti the sender's issuer sent already: a replay, accepted
     * and doing nothing again.
     *
     * @param  array<string, mixed>  $claims  verified by verify()
     * @return array{type: string, jti: string, iat: int, userId: string|null}|null the signal as receive() takes it
     *
     * @throws SignalRefused
     */
    public function check(SignalSender $sender, array $claims): ?array
    {
        if (! in_array($this->tokens->issuer(), (array) ($claims['aud'] ?? null), true)) {
            throw new SignalRefused('invalid_audience', 'A SET sent here has this IdP\'s issuer as its aud.');
        }

        $now = $this->clock->now();
        $iat = $claims['iat'] ?? null;

        if (! is_int($iat) || $iat < $now->getTimestamp() - $this->maxAge() || $iat > $now->getTimestamp() + self::LEEWAY) {
            throw new SignalRefused('invalid_request', 'The SET\'s iat is more than '.$this->maxAge().' seconds ago, more than '.self::LEEWAY.' seconds ahead, or missing.');
        }

        $jti = $claims['jti'] ?? null;

        if (! is_string($jti) || $jti === '' || strlen($jti) > 255) {
            throw new SignalRefused('invalid_request', 'A SET has a jti of at most 255 characters.');
        }

        if (array_key_exists('sub', $claims) || array_key_exists('exp', $claims)) {
            throw new SignalRefused('invalid_request', 'A SET has neither sub nor exp (SSF 1.0 sections 4.1.2 and 4.1.7): its subject is in sub_id.');
        }

        $events = $claims['events'] ?? null;

        if (! is_array($events) || count($events) !== 1 || ! is_string($type = array_key_first($events)) || ! is_array($events[$type])) {
            throw new SignalRefused('invalid_request', 'A SET sent here holds exactly one event.');
        }

        if (! in_array($type, $sender->event_types, true)) {
            throw new SignalRefused('access_denied', "This sender may not send {$type}.");
        }

        $userId = $this->effects->signsOut($type) ? $this->personNamed($sender, $claims['sub_id'] ?? null) : null;

        if ($this->db->table($this->tables->name('received_signals'))->where(['issuer' => $sender->issuer, 'jti_hash' => hash('sha256', $jti)])->exists()) {
            return null;
        }

        return ['type' => $type, 'jti' => $jti, 'iat' => $iat, 'userId' => $userId];
    }

    /**
     * A signal check() accepted: its effect, its jti and its audit row,
     * committed together; nothing again for a jti stored since.
     *
     * @param  array{type: string, jti: string, iat: int, userId: string|null}  $signal
     */
    public function receive(SignalSender $sender, array $signal): void
    {
        ['type' => $type, 'jti' => $jti, 'iat' => $iat, 'userId' => $userId] = $signal;
        $now = $this->clock->now();

        $this->db->transaction(function () use ($sender, $jti, $iat, $now, $type, $userId) {
            $first = $this->db->table($this->tables->name('received_signals'))->insertOrIgnore([
                'issuer' => $sender->issuer,
                'jti_hash' => hash('sha256', $jti),
                'issued_at' => UtcDateTime::of($now->setTimestamp($iat)),
                'received_at' => UtcDateTime::of($now),
            ]);

            if ($first === 0) {
                return;
            }

            $this->securityEvents->signalReceived($userId, $sender->client_id, $this->effects->signsOut($type));

            if ($userId !== null) {
                $this->effects->apply($type, $userId);
            }

            $this->events->dispatch(new SignalReceived($sender->issuer, $sender->client_id, $type, $jti, $userId));
        });
    }

    /** Forget the jtis of SETs that are now too old to be accepted anyway; returns how many. */
    public function prune(): int
    {
        return $this->db->table($this->tables->name('received_signals'))
            ->where('issued_at', '<', UtcDateTime::of($this->clock->now()->sub(new DateInterval("PT{$this->maxAge()}S"))))
            ->delete();
    }

    /**
     * The person the subject names, or null for nobody Lanyard knows.
     *
     * @throws SignalRefused for a subject this sender may not use
     */
    private function personNamed(SignalSender $sender, mixed $subject, bool $inComplex = false): ?string
    {
        if (! is_array($subject) || ! is_string($subject['format'] ?? null)) {
            throw new SignalRefused('invalid_request', 'An event that signs a person out names them in sub_id (RFC 9493).');
        }

        return match ($subject['format']) {
            'iss_sub' => $this->bySub($sender, $subject),
            'email' => $this->byEmail($sender, $subject),
            'complex' => ! $inComplex && array_key_exists('user', $subject)
                ? $this->personNamed($sender, $subject['user'], true)
                : throw new SignalRefused('access_denied', 'A complex subject names its person in its user member, as iss_sub or email.'),
            default => throw new SignalRefused('access_denied', "This sender may not name people by {$subject['format']}."),
        };
    }

    /**
     * @param  array<mixed>  $subject
     *
     * @throws SignalRefused
     */
    private function bySub(SignalSender $sender, array $subject): ?string
    {
        if ($sender->client_id === null || ($subject['iss'] ?? null) !== $this->tokens->issuer()) {
            throw new SignalRefused('access_denied', 'Only an app sender names people by iss_sub: with this IdP\'s issuer and the sub its app knows them by.');
        }

        if (! is_string($subject['sub'] ?? null)) {
            throw new SignalRefused('invalid_request', 'An iss_sub subject has a sub (RFC 9493 section 3.2.3).');
        }

        return $this->subjects->userOf($sender->client_id, $subject['sub']);
    }

    /**
     * @param  array<mixed>  $subject
     *
     * @throws SignalRefused
     */
    private function byEmail(SignalSender $sender, array $subject): ?string
    {
        if ($sender->client_id !== null || ! $sender->email_subjects) {
            throw new SignalRefused('access_denied', 'This sender may not name people by email.');
        }

        if (! is_string($subject['email'] ?? null)) {
            throw new SignalRefused('invalid_request', 'An email subject has an email (RFC 9493 section 3.2.2).');
        }

        $person = $this->people->findByLogin($subject['email']);

        return $person === null ? null : (string) $person->getAuthIdentifier();
    }

    private function maxAge(): int
    {
        return (int) $this->config->get('lanyard.signals.max_age', self::MAX_AGE);
    }

    /** @return array<string, mixed>|null a JWT segment's JSON object, or null for anything else */
    private static function object(string $segment): ?array
    {
        $json = base64_decode(strtr($segment, '-_', '+/'), true);
        $value = is_string($json) && str_starts_with($json, '{') ? json_decode($json, true) : null;

        return is_array($value) ? $value : null;
    }
}
