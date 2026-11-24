<?php

namespace Lanyard\Http;

use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\OAuth\Psr7;
use Lanyard\OAuth\Repositories\ClientRepository;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The client a server-to-server request comes from (RFC 6749 2.3): a
 * confidential client by its secret, in HTTP Basic (client_secret_basic) or
 * the form body (client_secret_post), a public client by its client_id
 * alone. Once a client is authenticated, the request carries it as
 * ClientRepository::AUTHENTICATED, so the token endpoint's throttle
 * (ThrottleTokenRequests) counts the request against that client instead of
 * its address.
 */
final readonly class ClientAuthentication
{
    public function __construct(private Clients $clients) {}

    /**
     * Only from a form body (FormBody): under a JSON content type Laravel
     * reads the request bag from the JSON instead.
     *
     * @throws OAuthServerException invalid_client (401, with WWW-Authenticate when it came in Basic) for no client, an
     *                              unknown or revoked one, a confidential one without its secret and a public one with a
     *                              secret; invalid_request for a body that isn't a form and for credentials sent two
     *                              ways at once
     */
    public function authenticate(Request $request): Client
    {
        if (! FormBody::is($request)) {
            throw OAuthServerException::invalidRequest('Content-Type', 'Send the request as application/x-www-form-urlencoded.');
        }

        [$id, $secret] = $this->credentials($request);
        $client = $id === null ? null : $this->clients->findFor($request, $id);

        if ($client === null || ! $this->proves($client, $secret)) {
            throw OAuthServerException::invalidClient(Psr7::request($request));
        }

        $request->attributes->set(ClientRepository::AUTHENTICATED, $client->id);

        return $client;
    }

    private function proves(Client $client, ?string $secret): bool
    {
        if (! $client->confidential()) {
            return $secret === null || $secret === '';
        }

        return $secret !== null && $secret !== '' && $this->clients->authenticates($client, $secret);
    }

    /**
     * The client a request names, as league reads it at the token endpoint
     * (its parseParam()): the form body's client_id, trimmed, unless that's
     * empty, then HTTP Basic's, never the query string; '' for none. Not
     * left to a host's TrimStrings and ConvertEmptyStringsToNull, which it
     * may not run. What the rate limits of the token, revocation and
     * introspection endpoints are keyed on, and the client authenticate()
     * looks for.
     */
    public static function namedClient(Request $request): string
    {
        $id = self::formId($request);

        return $id ?? trim((string) $request->getUser());
    }

    /**
     * The client ID (namedClient()) and secret, from Basic or else the form
     * body, never the query string. A client_id in the body naming the
     * client Basic names is no second way; anything else in both is (RFC
     * 6749 2.3: "MUST NOT use more than one authentication method in each
     * request").
     *
     * @return array{?string, ?string}
     *
     * @throws OAuthServerException
     */
    private function credentials(Request $request): array
    {
        $formId = self::formId($request);
        $formSecret = $request->request->get('client_secret');

        if ($request->getUser() === null) {
            return [$formId, is_string($formSecret) ? $formSecret : null];
        }

        // Past this, the form's client_id is absent or Basic's, so the ID
        // is the one namedClient() gives.
        $basicId = trim($request->getUser());

        if ($formSecret !== null || ($formId !== null && $formId !== $basicId)) {
            throw OAuthServerException::invalidRequest('client_secret', 'Authenticate the client one way only: HTTP Basic or the form body.');
        }

        return [$basicId === '' ? null : $basicId, $request->getPassword()];
    }

    /** The form body's client_id, trimmed, or null when it's missing or empty. */
    private static function formId(Request $request): ?string
    {
        $id = $request->request->get('client_id');
        $id = is_scalar($id) ? trim((string) $id) : '';

        return $id === '' ? null : $id;
    }
}
