<?php

namespace Lanyard\Clients;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\PublicConnection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Clients known by the URL of their metadata document, which they send as
 * their client_id (draft-ietf-oauth-client-id-metadata-document-03): off unless
 * lanyard.client_metadata_documents is enabled, and then only on the hosts it
 * allows. The document is fetched as the IdP's own requests are
 * (PublicConnection), never through a redirect, and read only while it is
 * small; it has to name its own URL as client_id and may declare no
 * authentication method but none. Clients::find() asks here and alone stores
 * what comes back, for as long as lifetime() says. A document that can't be
 * fetched or doesn't hold up is never kept.
 */
final readonly class MetadataDocuments
{
    /** The most of a document read (draft-03 section 6.1: 5 kilobytes). */
    public const int MAX_BYTES = 5120;

    /** Seconds a fetch may take in all: someone is waiting at the authorize endpoint. */
    private const int TIMEOUT = 3;

    /**
     * Holds the HTTP client factory and the logger, though Clients (in many
     * controllers' constructors) holds it: Http::fake() fakes the factory
     * in place, so a fake made after the first request still reaches it
     * (docs/dependency-injection.md, section 28).
     */
    public function __construct(
        private Factory $http,
        private Repository $config,
        private Validation $validation,
        private HttpsRequirement $https,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /** Whether the client ID may be a metadata document's URL now: the feature is on, the URL is one draft-03 allows, and its host is allowed. */
    public function allows(string $clientId): bool
    {
        if (! $this->config->get('lanyard.client_metadata_documents.enabled') || ! self::isClientIdUrl($clientId)) {
            return false;
        }

        $allowed = array_map(strtolower(...), (array) $this->config->get('lanyard.client_metadata_documents.allowed_hosts', []));

        return in_array(strtolower((string) parse_url($clientId, PHP_URL_HOST)), $allowed, true);
    }

    /**
     * Draft-03 section 3: https, a path other than /, no user name,
     * password, fragment or dot segments (encoded ones too, which a server
     * may decode); and at most 255 characters, the clients' ID column.
     */
    public static function isClientIdUrl(string $clientId): bool
    {
        $parts = parse_url($clientId);
        $path = $parts['path'] ?? '';

        return strlen($clientId) <= 255
            && str_starts_with($clientId, 'https://')
            && filter_var($clientId, FILTER_VALIDATE_URL) !== false
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! str_contains($clientId, '#')
            && $path !== '' && $path !== '/'
            && array_intersect(explode('/', rawurldecode($path)), ['.', '..']) === [];
    }

    /**
     * The client's columns from the document at its URL, fetched now, or
     * null when that fails or the document doesn't hold up (logged, so an
     * operator can tell the agent why). Public, so only none: a document
     * declaring a secret or any other method is refused (draft-03 section
     * 4.1). Its redirect URIs as it declares them, each held to the rule an
     * operator's are (ClientRegistrations::redirectUriRules()) and matched
     * exactly at authorize (league); the refresh token grant only when it
     * lists it.
     *
     * @return array{name: string, redirect_uris: list<string>, grant_types: list<string>, metadata_document_fetched_at: DateTimeImmutable, metadata_document_expires_at: DateTimeImmutable}|null
     */
    public function fetch(string $url): ?array
    {
        $connection = new PublicConnection($this->https->applies());
        $tooBig = false;

        try {
            $response = $this->http->acceptJson()->timeout(self::TIMEOUT)->withoutRedirecting()
                // curl stops reading past the limit, whether or not the size
                // was announced (as SenderKeys: Guzzle refuses CURLOPT_MAXFILESIZE),
                // and never inflates the answer, so a small compressed one can't
                // grow past it either. Asked for as it is (identity), so a server
                // that would compress sends it plain; one that compresses anyway
                // sends what isn't JSON as sent, and is refused.
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions(['decode_content' => false, 'progress' => function (int $expected, int $received) use (&$tooBig): bool {
                    return $tooBig = $expected > self::MAX_BYTES || $received > self::MAX_BYTES;
                }])
                ->withOptions($connection->options())
                ->when($this->config->get('lanyard.ca_bundle'), fn ($request, string $ca) => $request->withOptions(['verify' => $ca]))
                ->get($url);
        } catch (ConnectionException|RequestException $exception) {
            // An error answer whose read was stopped (too big) comes as a RequestException, a 200's as a ConnectionException.
            return $this->refuse($url, match (true) {
                $exception instanceof RequestException => "it answered {$exception->response->status()}, not 200 (redirects aren't followed).",
                $tooBig => 'it is over '.self::MAX_BYTES.' bytes.',
                $connection->wasRefused() => $connection->refusal()->getMessage(),
                default => $exception->getMessage(),
            });
        }

        if ($response->status() !== 200) {
            return $this->refuse($url, "it answered {$response->status()}, not 200 (redirects aren't followed).");
        }

        $body = $response->body();
        $document = strlen($body) > self::MAX_BYTES ? null : json_decode($body, true);

        if (! is_array($document)) {
            return $this->refuse($url, 'it isn\'t a JSON object of at most '.self::MAX_BYTES.' bytes.');
        }

        if (($document['client_id'] ?? null) !== $url) {
            return $this->refuse($url, 'its client_id isn\'t its URL.');
        }

        $validator = $this->validation->make($document, [
            'client_secret' => ['prohibited'],
            'client_secret_expires_at' => ['prohibited'],
            'token_endpoint_auth_method' => ['sometimes', 'string', 'in:none'],
            'token_endpoint_auth_methods_supported' => ['sometimes', 'array', 'list'],
            'token_endpoint_auth_methods_supported.*' => ['string', 'in:none'],
            'client_name' => ['filled', 'string', 'max:100'],
            'grant_types' => ['sometimes', 'array', 'list'],
            'grant_types.*' => ['string'],
            'redirect_uris' => ['required', 'array', 'list'],
            'redirect_uris.*' => ['required', 'string', ...ClientRegistrations::redirectUriRules($this->https->applies())],
        ]);

        if ($validator->fails()) {
            return $this->refuse($url, implode(' ', $validator->errors()->all()));
        }

        $now = $this->clock->now();

        return [
            'name' => $document['client_name'] ?? (string) parse_url($url, PHP_URL_HOST),
            'redirect_uris' => $document['redirect_uris'],
            'grant_types' => array_values(array_intersect(['authorization_code', 'refresh_token'], $document['grant_types'] ?? ['authorization_code'])),
            'metadata_document_fetched_at' => $now,
            'metadata_document_expires_at' => $now->add(new DateInterval('PT'.$this->lifetime($response->header('Cache-Control')).'S')),
        ];
    }

    /**
     * Seconds to keep a document (draft-03 section 6.2): its Cache-Control
     * max-age, held between the configured minimum and maximum; the
     * minimum without one, or with no-store or no-cache.
     */
    private function lifetime(string $cacheControl): int
    {
        $minimum = (int) $this->config->get('lanyard.client_metadata_documents.min_cache_seconds', 300);
        $maximum = (int) $this->config->get('lanyard.client_metadata_documents.max_cache_seconds', 3600);
        $maxAge = preg_match('/(?:^|,)\s*max-age\s*=\s*"?(\d+)"?\s*(?:,|$)/i', $cacheControl, $match) === 1 && preg_match('/\bno-(store|cache)\b/i', $cacheControl) !== 1
            ? (int) $match[1]
            : 0;

        return max($minimum, min($maxAge, $maximum));
    }

    private function refuse(string $url, string $reason): null
    {
        $this->log->warning("Lanyard refused the client metadata document at {$url}: {$reason}");

        return null;
    }
}
