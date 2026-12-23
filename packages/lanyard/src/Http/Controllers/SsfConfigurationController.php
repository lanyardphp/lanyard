<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\JsonResponse;
use Lanyard\Models\Stream;
use Lanyard\Signing\Tokens;

/**
 * GET /.well-known/ssf-configuration{issuer path}: the transmitter's
 * configuration (SSF 1.0 section 7.1), as the CAEP interoperability
 * profile asks for it. SETs are signed with the ID tokens' keys, and the
 * management API takes client credentials tokens (RFC 6749). Every person
 * with a grant at a client, while they may use it, is a subject of its
 * stream (default_subjects ALL).
 *
 * @internal
 */
final readonly class SsfConfigurationController
{
    public function __construct(private Tokens $tokens, private UrlGenerator $urls, private ResponseFactory $responses) {}

    public function __invoke(): JsonResponse
    {
        // On the issuer's scheme and host, as discovery's endpoints are.
        $issuer = $this->tokens->issuer();
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $issuer);
        $url = fn (string $route) => $origin.$this->urls->route($route, absolute: false);

        return $this->responses->json([
            'spec_version' => '1_0',
            'issuer' => $issuer,
            'jwks_uri' => $url('lanyard.jwks'),
            'delivery_methods_supported' => [Stream::PUSH, Stream::POLL],
            'configuration_endpoint' => $url('lanyard.ssf.stream.read'),
            'status_endpoint' => $url('lanyard.ssf.status'),
            'verification_endpoint' => $url('lanyard.ssf.verify'),
            'authorization_schemes' => [['spec_urn' => 'urn:ietf:rfc:6749']],
            'default_subjects' => 'ALL',
        ], headers: ['Cache-Control' => 'public, max-age=3600']);
    }
}
