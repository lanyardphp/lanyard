<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\HostSessions;
use Lanyard\Models\Client;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;
use Symfony\Component\HttpFoundation\Response;

/**
 * RP-initiated logout (OpenID Connect RP-Initiated Logout 1.0). Signs the
 * person out of the host the host's own way, which ends the host session,
 * so every client that had a token in it gets a back-channel logout token.
 * A plain link from anywhere could log people out, so without a valid
 * id_token_hint for this very person and session, from a client still signed
 * in to it, it asks first, and only the question's own form counts as a yes.
 */
final readonly class EndSessionController
{
    public function __construct(
        private Clients $clients,
        private Tokens $tokens,
        private Subjects $subjects,
        private Factory $auth,
        private Repository $config,
        private ResponseFactory $responses,
        private Redirector $redirector,
        private UrlGenerator $urls,
    ) {}

    /** GET {prefix}/logout, which is also where a client's POST lands. */
    public function logOut(Request $request, HostSessions $hostSessions, IdpSessions $idpSessions): Response
    {
        [$claims, $client, $redirect] = $this->logoutRequest($request);

        $user = $this->auth->guard($this->config->get('lanyard.guard'))->user();

        if ($user !== null && ! $this->hintIsForThisSession($request, $hostSessions, $idpSessions, $claims, $client, $user)) {
            return $this->responses->view($this->config->get('lanyard.views.logout'), [
                ...$this->pageData(),
                'client' => $client,
                'parameters' => array_filter($request->only(['id_token_hint', 'client_id', 'post_logout_redirect_uri', 'state']), 'is_string'),
                'confirmUrl' => $this->urls->route('lanyard.logout.confirm'),
                'csrfToken' => $request->session()->token(),
            ]);
        }

        return $this->endSession($request, $hostSessions, $redirect);
    }

    /** POST {prefix}/logout/confirm: the question's form, through the CSRF check every form gets. */
    public function confirm(Request $request, HostSessions $hostSessions): Response
    {
        [, , $redirect] = $this->logoutRequest($request);

        return $this->endSession($request, $hostSessions, $redirect);
    }

    /**
     * A hint that isn't an ID token from here (forged, or signed by a key
     * since revoked or dropped, as every app's stored one is right after a
     * revocation) isn't used, and the browser isn't sent back to the client
     * (RP-Initiated Logout 1.0, section 4), but signing out is still offered:
     * refusing would leave the person signed in here after their app signed
     * them out.
     *
     * @return array{array<string, mixed>|null, Client|null, string|null} the hint's claims, the client, and where to send the browser afterwards
     */
    private function logoutRequest(Request $request): array
    {
        $hint = $request->input('id_token_hint');
        $claims = is_string($hint) && $hint !== '' ? $this->tokens->readHint($hint) : null;

        $audience = $claims === null ? null : ((array) $claims['aud'])[0] ?? null;
        $clientId = $request->input('client_id', $audience);

        if ($audience !== null && $clientId !== $audience) {
            $this->refuse('client_id and id_token_hint name different clients.');
        }

        $client = is_string($clientId) ? $this->clients->findFor($request->ip(), $clientId) : null;

        if (filled($hint) && $claims === null) {
            return [null, $client, null];
        }

        $redirect = $request->input('post_logout_redirect_uri');

        if ($redirect !== null) {
            if ($client === null || ! in_array($redirect, $client->post_logout_redirect_uris, true)) {
                $this->refuse('post_logout_redirect_uri is not registered for this client.');
            }

            if (is_string($state = $request->input('state')) && $state !== '') {
                $redirect .= (str_contains($redirect, '?') ? '&' : '?').http_build_query(['state' => $state]);
            }
        }

        return [$claims, $client, $redirect];
    }

    private function endSession(Request $request, HostSessions $hostSessions, ?string $redirect): Response
    {
        if ($this->auth->guard($this->config->get('lanyard.guard'))->check()) {
            $hostSessions->signOut($request);
        }

        return $redirect !== null ? $this->redirector->away($redirect) : $this->redirector->to('/');
    }

    /** @param  array<string, mixed>|null  $claims */
    private function hintIsForThisSession(Request $request, HostSessions $hostSessions, IdpSessions $idpSessions, ?array $claims, ?Client $client, Authenticatable $user): bool
    {
        if ($claims === null || $client === null || ! $this->subjects->matches($client, $user, (string) ($claims['sub'] ?? ''))) {
            return false;
        }

        $session = $hostSessions->current($request);

        return $session !== null && $idpSessions->sidMatches($session->handle, $client->id, (string) ($claims['sid'] ?? ''));
    }

    private function refuse(string $reason): never
    {
        throw new HttpResponseException($this->responses->view($this->config->get('lanyard.views.error'), [...$this->pageData(), 'reason' => $reason], 400));
    }

    /**
     * What every page of Lanyard's shows, its layout included: the host's
     * name, and its home page to go back to.
     *
     * @return array{appName: mixed, homeUrl: string}
     */
    private function pageData(): array
    {
        return ['appName' => $this->config->get('app.name'), 'homeUrl' => $this->urls->to('/')];
    }
}
