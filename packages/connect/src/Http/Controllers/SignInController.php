<?php

namespace Lanyard\Connect\Http\Controllers;

use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Connect\InvalidToken;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\ShadowUsers;
use Lanyard\Connect\SsoSessions;
use Psr\Log\LoggerInterface;

class SignInController
{
    /** Errors that just mean "no provider session to sign in silently with". */
    private const array SILENT_FAILURES = ['login_required', 'interaction_required', 'consent_required', 'account_selection_required'];

    public function __construct(
        private readonly Providers $providers,
        private readonly Factory $auth,
        private readonly Repository $config,
        private readonly Redirector $redirector,
        private readonly UrlGenerator $urls,
        private readonly SsoSessions $sessions,
        private readonly ShadowUsers $users,
    ) {}

    /** Send the browser to the provider to sign in. */
    public function redirect(Request $request, OidcClients $clients, ?string $provider = null): RedirectResponse
    {
        return $this->redirector->away($clients->for($provider)->beginSignIn(
            $this->urls->route('oidc.callback'),
            intended: $this->safeIntended($request->session()->pull('url.intended')),
        ));
    }

    /**
     * A sign in another party starts (OIDC Core section 4), with the provider
     * whose issuer is exactly iss, landing on target_link_uri when it's on
     * this app and at home otherwise. Someone signed in here already just
     * goes there. A login_hint goes on to the provider, as section 4 requires.
     */
    public function initiate(Request $request, OidcClients $clients): RedirectResponse
    {
        $provider = $this->providers->nameOfIssuer($this->text($request, 'iss'));

        if ($provider === null) {
            return $this->redirector->to($this->home())->with('error', 'Sign in failed: the link came from an identity provider this app does not use.');
        }

        $target = $this->safeIntended($request->query('target_link_uri')) ?? $this->home();

        if ($request->user() !== null) {
            return $this->redirector->to($target);
        }

        $loginHint = $this->text($request, 'login_hint');

        return $this->redirector->away($clients->for($provider)->beginSignIn(
            $this->urls->route('oidc.callback'),
            $loginHint === '' ? [] : ['login_hint' => $loginHint],
            intended: $target,
        ));
    }

    public function callback(Request $request, OidcClients $clients, LoggerInterface $log): RedirectResponse
    {
        $flow = $clients->takeFlow($request->session(), $this->text($request, 'state'));

        if ($flow === null) {
            return $this->redirector->to($this->home())->with('error', 'That sign in link expired or was not started here. Try again.');
        }

        $oidc = $clients->for($flow['provider']);

        if (! $oidc->isFromTheIssuer($request->query('iss'))) {
            $log->warning('Refused an authorization response from another issuer.', ['provider' => $oidc->provider->name, 'iss' => $request->query('iss')]);

            return $this->refuse($request, 'Sign in failed: the answer did not come from the identity provider.');
        }

        $error = $this->text($request, 'error');

        if ($error !== '') {
            if ($flow['prompt'] === 'none' && in_array($error, self::SILENT_FAILURES, true)) {
                $request->session()->put('oidc.silent_failed', true);

                return $this->redirector->to($flow['intended'] ?? $this->home());
            }

            return $this->refuse($request, 'The identity provider said: '.$error);
        }

        try {
            ['claims' => $claims, 'id_token' => $idToken] = $oidc->finishSignIn($flow, $this->text($request, 'code'));
        } catch (InvalidToken $exception) {
            $log->warning('Refused a sign in from the IdP.', ['provider' => $oidc->provider->name, 'reason' => $exception->getMessage()]);

            return $this->refuse($request, 'Sign in failed: '.$exception->getMessage());
        }

        $user = $this->stillTheSamePerson($request, $oidc, $claims['sub']) ? $request->user() : $this->users->for($oidc->provider, $claims['sub']);

        $this->sessions->forget($request->session());

        $this->auth->guard()->login($user);
        $request->session()->regenerateToken();
        $request->session()->forget('oidc.silent_failed');
        $this->sessions->remember($request->session(), $oidc->provider->name, $claims);
        $request->session()->put('oidc.id_token', $idToken);

        return $this->redirector->to($flow['intended'] ?? $this->home());
    }

    /**
     * RP-initiated logout: end the local session, then have the provider end
     * its own (which logs out every other app that shares it, by back-channel).
     * A provider without an end-session endpoint only gets the local half.
     */
    public function logout(Request $request, OidcClients $clients): RedirectResponse
    {
        $oidc = $clients->for($request->session()->get('oidc.provider'));
        $idToken = $request->session()->get('oidc.id_token');

        $this->sessions->forgetProviderSession($request->session());
        $this->auth->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        try {
            $endSession = $oidc->discovery()['end_session_endpoint'] ?? null;
        } catch (ProviderUnreachable) {
            return $this->redirector->to($this->home())->with('error', 'You are signed out here, but the identity provider can’t be reached to sign you out there.');
        }

        if (! is_string($endSession) || $endSession === '') {
            return $this->redirector->to($this->home());
        }

        return $this->redirector->away($endSession.'?'.http_build_query(array_filter([
            'id_token_hint' => $idToken,
            'client_id' => $oidc->clientId(),
            'post_logout_redirect_uri' => $this->home(),
        ]), '', '&', PHP_QUERY_RFC3986));
    }

    /** A query parameter given once, as text: empty when it's missing or given as a list (state[]=…). */
    private function text(Request $request, string $name): string
    {
        $value = $request->query($name);

        return is_string($value) ? $value : '';
    }

    /**
     * A sign in the provider answered, failed here. The home page stops
     * trying a silent sign in for this session: a provider that answers
     * wrongly every time would otherwise keep the browser going back and forth.
     */
    private function refuse(Request $request, string $error): RedirectResponse
    {
        $request->session()->put('oidc.silent_failed', true);

        return $this->redirector->to($this->home())->with('error', $error);
    }

    /**
     * Signed in here already as this subject of this provider (a step-up):
     * they keep their user, however the app signed them in first.
     */
    private function stillTheSamePerson(Request $request, OidcClient $oidc, string $sub): bool
    {
        return $request->user() !== null
            && $request->session()->get('oidc.provider', $this->providers->defaultName()) === $oidc->provider->name
            && $request->session()->get('oidc.claims.sub') === $sub;
    }

    private function home(): string
    {
        return $this->urls->to((string) $this->config->get('lanyard-connect.home', '/'));
    }

    /** Only ever come back to a path on this app. */
    private function safeIntended(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $root = rtrim($this->urls->to('/'), '/');

        return $url === $root || str_starts_with($url, $root.'/') ? $url : null;
    }
}
