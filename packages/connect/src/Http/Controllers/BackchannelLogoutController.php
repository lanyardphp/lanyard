<?php

namespace Lanyard\Connect\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Connect\InvalidToken;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\SsoSessions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * OIDC Back-Channel Logout 1.0: the provider POSTs a signed logout token
 * here when one of its sessions ends, and every local session tied to it
 * goes. The route names the provider (the default one without a name), and
 * only that provider's keys, issuer and sessions are used.
 *
 * @internal
 */
class BackchannelLogoutController
{
    public function __construct(private readonly ResponseFactory $responses, private readonly SsoSessions $sessions) {}

    public function __invoke(Request $request, OidcClients $clients, LoggerInterface $log, ?string $provider = null): JsonResponse
    {
        $oidc = $clients->for($provider);
        $given = $request->input('logout_token');
        $token = is_string($given) ? $given : '';

        try {
            $claims = $oidc->validateLogoutToken($token);
            $isNew = $oidc->recordLogout($claims, $token);
        } catch (InvalidToken $exception) {
            $log->warning('Refused a back-channel logout.', ['provider' => $oidc->provider->name, 'reason' => $exception->getMessage()]);

            return $this->respond(['error' => 'invalid_request', 'error_description' => $exception->getMessage()], 400);
        } catch (ProviderUnreachable $exception) {
            // Its keys can't be fetched to check the token: the provider sends it again after a 5xx.
            return $this->respond(['error' => 'temporarily_unavailable', 'error_description' => $exception->getMessage()], 503);
        }

        if ($isNew) {
            $this->endSessions($oidc, $claims);
        }

        return $this->respond([], 200);
    }

    /** @param  array<string, mixed>  $claims  a valid logout token's */
    private function endSessions(OidcClient $oidc, array $claims): void
    {
        try {
            // validateLogoutToken() checks sub only without a sid; with one, the sid alone decides.
            $sub = is_string($claims['sub'] ?? null) ? $claims['sub'] : null;
            $this->sessions->end($oidc->provider, $sub, $claims['sid'] ?? null, $claims['iat']);
        } catch (Throwable $exception) {
            // The provider sends it again after a 5xx, with the same jti.
            $oidc->forgetLogoutToken($claims['jti']);

            throw $exception;
        }
    }

    /** @param  array<string, string>  $body */
    private function respond(array $body, int $status): JsonResponse
    {
        return $this->responses->json((object) $body, $status, ['Cache-Control' => 'no-store']);
    }
}
