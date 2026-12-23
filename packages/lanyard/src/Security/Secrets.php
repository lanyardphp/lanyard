<?php

namespace Lanyard\Security;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Encryption\Encrypter;
use Lanyard\Support\Base64Url;
use RuntimeException;
use SensitiveParameter;

/**
 * Lanyard's own secrets (LANYARD_SECRETS), never APP_KEY: they MAC access
 * and refresh tokens and invited addresses, encrypt authorization codes, and
 * encrypt what is stored, such as the signing keys, the host's session
 * handles and what a refresh token hands on.
 *
 * Several can be configured, the current one first, so they can rotate. A
 * MAC or ciphertext starts with the ID of the secret it was made with, and
 * any configured one is accepted. Each purpose gets a key of its own,
 * derived with HKDF, so a value made for one thing means nothing as another.
 *
 * @internal
 */
final readonly class Secrets
{
    public const string ACCESS_TOKENS = 'access-tokens';

    public const string AUTH_CODES = 'auth-codes';

    public const string INVITATIONS = 'invitations';

    public const string REFRESH_TOKENS = 'refresh-tokens';

    public const string REFRESH_TOKEN_CONTEXTS = 'refresh-token-contexts';

    /** The host's session handles. The value names what they once were (Keyring's registry IDs): it derives the key, so it stays. */
    public const string SESSION_HANDLES = 'registry-ids';

    public const string SIGNING_KEYS = 'signing-keys';

    /** The authorization header a receiver asked its pushed SETs to carry. */
    public const string STREAM_AUTHORIZATION = 'stream-authorization';

    /** The SETs in the outbox, each signed once and kept until it's sent. */
    public const string SECURITY_EVENT_TOKENS = 'security-event-tokens';

    /** Between a secret's ID and the MAC or ciphertext: in neither, and allowed in a bearer token. */
    private const string SEPARATOR = '~';

    private const int MINIMUM_BYTES = 32;

    private const string HOW_TO_SET = 'LANYARD_SECRETS is a comma-separated list of "id:base64-secret", the current one first; make a secret with `openssl rand -base64 32`.';

    /** Read on every call, so a secret configured after boot (a test, a rotation) counts at once. */
    public function __construct(private Repository $config) {}

    /** A MAC of the value under the current secret, with that secret's ID. */
    public function sign(string $purpose, string $value): string
    {
        [$id, $secret] = $this->current();

        return $id.self::SEPARATOR.self::mac($secret, $purpose, $value);
    }

    public function verify(string $purpose, string $value, string $signature): bool
    {
        [$id, $mac] = array_pad(explode(self::SEPARATOR, $signature, 2), 2, '');
        $secret = $this->all()[$id] ?? null;

        return $secret !== null && hash_equals(self::mac($secret, $purpose, $value), $mac);
    }

    public function encrypt(string $purpose, #[SensitiveParameter] string $plaintext): string
    {
        [$id, $secret] = $this->current();

        return $id.self::SEPARATOR.self::encrypter($secret, $purpose)->encryptString($plaintext);
    }

    public function decrypt(string $purpose, string $ciphertext): string
    {
        [$id, $payload] = array_pad(explode(self::SEPARATOR, $ciphertext, 2), 2, '');

        $secret = $this->all()[$id] ?? throw new RuntimeException(
            "This was encrypted with OIDC secret \"{$id}\", which LANYARD_SECRETS no longer has: put it back behind the current one.",
        );

        return self::encrypter($secret, $purpose)->decryptString($payload);
    }

    /** @return array{string, string} the current secret's ID and bytes */
    private function current(): array
    {
        $secrets = $this->all();
        $id = array_key_first($secrets);

        return [(string) $id, $secrets[$id]];
    }

    /**
     * The configured secrets' bytes by ID, the current one first.
     *
     * @return non-empty-array<string, string>
     */
    private function all(): array
    {
        $configured = trim((string) $this->config->get('lanyard.secrets'));

        if ($configured === '') {
            throw new RuntimeException('Set LANYARD_SECRETS: Lanyard needs a secret of its own, not APP_KEY. '.self::HOW_TO_SET);
        }

        $secrets = [];

        foreach (explode(',', $configured) as $entry) {
            [$id, $secret] = self::parse(trim($entry));

            if (isset($secrets[$id])) {
                throw new RuntimeException("LANYARD_SECRETS names secret \"{$id}\" twice. ".self::HOW_TO_SET);
            }

            $secrets[$id] = $secret;
        }

        return $secrets;
    }

    /** @return array{string, string} the ID and the secret's bytes */
    private static function parse(string $entry): array
    {
        [$id, $encoded] = array_pad(explode(':', $entry, 2), 2, '');
        $secret = base64_decode($encoded, true);

        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $id) !== 1 || $secret === false) {
            throw new RuntimeException('A LANYARD_SECRETS entry isn\'t "id:base64-secret" (the ID: up to 32 letters, digits, - or _). '.self::HOW_TO_SET);
        }

        if (strlen($secret) < self::MINIMUM_BYTES) {
            throw new RuntimeException("OIDC secret \"{$id}\" is ".strlen($secret).' bytes; it needs at least '.self::MINIMUM_BYTES.' random bytes. '.self::HOW_TO_SET);
        }

        return [$id, $secret];
    }

    private static function key(#[SensitiveParameter] string $secret, string $purpose): string
    {
        return hash_hkdf('sha256', $secret, 32, 'lanyard:'.$purpose);
    }

    private static function mac(#[SensitiveParameter] string $secret, string $purpose, string $value): string
    {
        return Base64Url::encode(hash_hmac('sha256', $value, self::key($secret, $purpose), true));
    }

    private static function encrypter(#[SensitiveParameter] string $secret, string $purpose): Encrypter
    {
        return new Encrypter(self::key($secret, $purpose), 'aes-256-gcm');
    }
}
