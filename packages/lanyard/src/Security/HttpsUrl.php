<?php

namespace Lanyard\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Outside local and testing (HttpsRequirement), a URL that codes, tokens or
 * people are sent to has to be https: anything sent in the clear can be read
 * and replayed on the way. A redirect back to the loopback IP literal a native app listens
 * on never leaves the device (RFC 8252 7.3); "localhost" isn't one of them
 * (RFC 8252 8.3: NOT RECOMMENDED, since a name can resolve elsewhere).
 *
 * @internal
 */
final readonly class HttpsUrl implements ValidationRule
{
    private const array LOOPBACK_HOSTS = ['127.0.0.1', '[::1]'];

    /** @param  bool  $required  whether https is required here (HttpsRequirement) */
    public function __construct(private bool $required, private bool $loopbackAllowed = false) {}

    public static function isHttps(string $url): bool
    {
        return self::scheme($url) === 'https';
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->required || ! is_string($value) || self::isHttps($value) || $this->isLoopbackRedirect($value)) {
            return;
        }

        $fail($this->loopbackAllowed
            ? 'The :attribute field must be an https URL, or http on 127.0.0.1 or [::1].'
            : 'The :attribute field must be an https URL.');
    }

    private function isLoopbackRedirect(string $url): bool
    {
        return $this->loopbackAllowed
            && self::scheme($url) === 'http'
            && in_array(parse_url($url, PHP_URL_HOST), self::LOOPBACK_HOSTS, true);
    }

    private static function scheme(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME));
    }
}
