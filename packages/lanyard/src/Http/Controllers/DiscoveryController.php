<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Claims\UserClaims;
use Lanyard\Contracts\Assurance;
use Lanyard\Scopes;
use Lanyard\Signing\Tokens;

/**
 * GET {issuer path}/.well-known/openid-configuration (OpenID Connect Discovery 1.0).
 *
 * @internal
 */
final readonly class DiscoveryController
{
    public function __construct(
        private Assurance $assurance,
        private Scopes $scopes,
        private Tokens $tokens,
        private UrlGenerator $urls,
        private ResponseFactory $responses,
        private Repository $config,
    ) {}

    public function __invoke(): JsonResponse
    {
        // On the issuer's scheme and host, whatever host this request came
        // in on; the routes' own paths, which an issuer's path isn't part of.
        $issuer = $this->tokens->issuer();
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $issuer);
        $url = fn (string $route) => $origin.$this->urls->route($route, absolute: false);

        return $this->responses->json([
            'issuer' => $issuer,
            'authorization_endpoint' => $url('lanyard.authorize'),
            'token_endpoint' => $url('lanyard.token'),
            'userinfo_endpoint' => $url('lanyard.userinfo'),
            'jwks_uri' => $url('lanyard.jwks'),
            'end_session_endpoint' => $url('lanyard.logout'),
            'revocation_endpoint' => $url('lanyard.revoke'),
            'revocation_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'client_credentials', 'refresh_token'],
            'subject_types_supported' => ['pairwise'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'acr_values_supported' => AcrLevels::of($this->assurance)->all(),
            'prompt_values_supported' => ['none', 'login', 'consent'],
            'scopes_supported' => $this->scopes->names(),
            'claims_supported' => ['iss', 'sub', 'aud', 'exp', 'iat', 'auth_time', 'nonce', 'acr', 'amr', 'sid', 'azp', ...Arr::flatten(UserClaims::BY_SCOPE)],
            'claims_parameter_supported' => true,
            'request_parameter_supported' => false,
            'request_uri_parameter_supported' => false,
            'backchannel_logout_supported' => true,
            'backchannel_logout_session_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            // Only for a confidential client: it answers who a token is for.
            'introspection_endpoint' => $url('lanyard.introspect'),
            'introspection_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            // Only while agents may name the URL of their metadata document as client_id (Lanyard\Clients\MetadataDocuments).
            ...($this->config->get('lanyard.client_metadata_documents.enabled') ? ['client_id_metadata_document_supported' => true] : []),
        ], headers: ['Cache-Control' => 'public, max-age=3600']);
    }
}
