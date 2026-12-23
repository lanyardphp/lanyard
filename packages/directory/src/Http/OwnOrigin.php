<?php

namespace Lanyard\Directory\Http;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Lanyard\Models\Client;

/**
 * A link to one of the client's own redirect origins, so the IdP's email can't be made to send people anywhere else.
 *
 * @internal
 */
final readonly class OwnOrigin implements ValidationRule
{
    public function __construct(private Client $client) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! in_array(self::origin($value), array_map(self::origin(...), $this->client->redirect_uris), true)) {
            $fail('The invite link has to point at one of the app\'s own redirect origins.');
        }
    }

    /** scheme://host[:port], lowercased, default ports left out. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $port = $parts['port'] ?? null;

        return $scheme.'://'.strtolower($parts['host'] ?? '').($port !== null && $port !== ['http' => 80, 'https' => 443][$scheme] ? ":{$port}" : '');
    }
}
