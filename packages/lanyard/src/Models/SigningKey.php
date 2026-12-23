<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;
use Lanyard\Security\Secrets;
use Lanyard\Signing\SigningKeyState;
use Lanyard\Support\Base64Url;
use Lanyard\Support\UtcDateTime;
use RuntimeException;

/**
 * One of Lanyard's RS256 keys for ID and logout tokens (Lanyard\Signing\SigningKeys).
 *
 * @property string $kid the public key's RFC 7638 thumbprint
 * @property SigningKeyState $state
 * @property non-empty-string $public_key PEM
 * @property string $private_key PEM, encrypted with the OIDC secret
 * @property CarbonInterface $created_at when it was made and published
 * @property CarbonInterface|null $retired_at
 */
class SigningKey extends Model
{
    protected $primaryKey = 'kid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $hidden = ['private_key'];

    public function getTable(): string
    {
        return Lanyard::table('signing_keys');
    }

    protected function casts(): array
    {
        return ['state' => SigningKeyState::class, 'retired_at' => UtcDateTime::class];
    }

    /**
     * A new 2048-bit RSA key, not yet saved, to be the next one.
     *
     * @internal SigningKeys calls it
     */
    public static function generate(Secrets $secrets): self
    {
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

        if ($pair === false || ! openssl_pkey_export($pair, $privatePem) || ($details = openssl_pkey_get_details($pair)) === false) {
            throw new RuntimeException('OpenSSL could not make an RSA key: '.openssl_error_string());
        }

        $key = new self;
        $key->forceFill([
            'state' => SigningKeyState::Next,
            'public_key' => $details['key'],
            'private_key' => $secrets->encrypt(Secrets::SIGNING_KEYS, $privatePem),
        ]);
        $key->kid = $key->thumbprint();

        return $key;
    }

    /**
     * @return non-empty-string PEM
     *
     * @internal Lanyard's signing reads it
     */
    public function privateKey(Secrets $secrets): string
    {
        $pem = $secrets->decrypt(Secrets::SIGNING_KEYS, $this->private_key);

        if ($pem === '') {
            throw new RuntimeException("Signing key {$this->kid} has no private key.");
        }

        return $pem;
    }

    /**
     * Encrypted again, with the current OIDC secret.
     *
     * @internal SigningKeys calls it
     */
    public function encryptAgain(Secrets $secrets): void
    {
        $this->forceFill(['private_key' => $secrets->encrypt(Secrets::SIGNING_KEYS, $this->privateKey($secrets))])->save();
    }

    /** @return array{kty: 'RSA', use: 'sig', alg: 'RS256', kid: string, n: string, e: string} */
    public function jwk(): array
    {
        return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $this->kid, ...$this->modulusAndExponent()];
    }

    /** RFC 7638: the SHA-256 of the required members, in lexicographic order. */
    private function thumbprint(): string
    {
        ['n' => $n, 'e' => $e] = $this->modulusAndExponent();

        return Base64Url::encode(hash('sha256', json_encode(['e' => $e, 'kty' => 'RSA', 'n' => $n], JSON_THROW_ON_ERROR), true));
    }

    /** @return array{n: string, e: string} base64url */
    private function modulusAndExponent(): array
    {
        $key = openssl_pkey_get_public($this->public_key);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false || ! isset($details['rsa'])) {
            throw new RuntimeException("Signing key {$this->kid} is not an RSA key.");
        }

        return ['n' => Base64Url::encode($details['rsa']['n']), 'e' => Base64Url::encode($details['rsa']['e'])];
    }
}
