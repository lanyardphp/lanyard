<?php

namespace Lanyard\Connect\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Connect\InvalidToken;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Provider;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\ShadowUsers;
use Lanyard\Connect\SsoDomains;
use Lanyard\Connect\SsoSessions;
use Psr\Log\LoggerInterface;

/** @internal */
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
        private readonly SsoDomains $domains,
    ) {}

    /** Send the browser to the provider to sign in. */
    public function redirect(Request $request, OidcClients $clients, ?string $provider = null): RedirectResponse
    {
        return $this->redirector->away($clients->beginSignIn(
            $provider,
            intended: $this->safeIntended($request->session()->pull('url.intended')),
        ));
    }

    /**
     * A signed-in user connects their SSO identity to their account: a sign
     * in at the provider, bound to this user and this session, whose
     * identity the callback links to them (ShadowUsers::link()). A POST with
     * the CSRF token, so no other site can start one, behind a recent
     * password confirmation (routes.link_middleware).
     */
    public function link(Request $request, OidcClients $clients, ?string $provider = null): RedirectResponse
    {
        return $this->redirector->away($clients->beginSignIn(
            $provider,
            intended: $this->safeIntended($this->urls->previous()),
            linkTo: (string) $request->user()?->getAuthIdentifier(),
        ));
    }

    /**
     * A signed-in user disconnects their SSO identity at a provider: the
     * person's next sign in with it is someone new, and every session it
     * signed in ends, this one too if it did (someone else may have linked
     * it). Refused when it would leave them no way to sign in. A DELETE with
     * the CSRF token, behind the same confirmation as linking.
     */
    public function unlink(Request $request, ?string $provider = null): RedirectResponse
    {
        $user = $request->user();
        $provider = $this->providers->named($provider);

        if (! $user instanceof Model || ! $this->leavesAWayToSignIn($user, $provider)) {
            return $this->redirector->back()->with('error', 'Disconnecting failed: you would have no way left to sign in.');
        }

        $sub = $this->users->unlink($provider, $user);

        if ($sub !== null) {
            $this->sessions->endSignedInBy($provider->name, $sub);
        }

        return $this->redirector->back();
    }

    /**
     * Email first: an address at an SSO domain (lanyard-connect.domains)
     * goes straight to its provider, which has to vouch for that domain.
     * Any other goes back to the app's login, the email kept as old input
     * for its password step.
     */
    public function email(Request $request, OidcClients $clients): RedirectResponse
    {
        $email = $request->input('email');
        $email = is_string($email) ? trim($email) : '';
        $provider = $this->domains->providerFor($email);

        if ($provider === null) {
            return $this->redirector->back()->withInput(['email' => $email]);
        }

        return $this->redirector->away($clients->beginSignIn(
            $provider,
            ['login_hint' => $email],
            intended: $this->safeIntended($request->session()->pull('url.intended')),
            domain: SsoDomains::domainOf($email),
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

        return $this->redirector->away($clients->beginSignIn(
            $provider,
            $loginHint === '' ? [] : ['login_hint' => $loginHint],
            intended: $target,
        ));
    }

    /**
     * The provider's answer, at its own redirect URI (OidcClients::callbackUrl()).
     * One anywhere else is refused before anything else, an error too: the
     * flow's provider could have sent the browser on to another provider,
     * and would be handed that one's code (a mix-up, OAuth 2.0 Security BCP
     * 4.4), which iss only catches when the provider sends it. With more
     * than one provider that includes the route's path alone.
     */
    public function callback(Request $request, OidcClients $clients, LoggerInterface $log, ?string $provider = null): RedirectResponse
    {
        $flow = $clients->takeFlow($request->session(), $this->text($request, 'state'));

        if ($flow === null) {
            return $this->redirector->to($this->home())->with('error', 'That sign in link expired or was not started here. Try again.');
        }

        if ($clients->callbackSegment($flow['provider']) !== $provider) {
            $log->warning('Refused an authorization response at another redirect URI than its provider\'s.', ['provider' => $flow['provider'], 'at' => $provider]);

            return $this->refuse($request, 'Sign in failed: the answer did not come from the identity provider.');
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
            $this->domains->assertProviderVouches($oidc->provider, $claims, $flow['domain'] ?? null);

            $user = match (true) {
                isset($flow['link_to']) => $this->userLinking($request, $flow['link_to']),
                $this->stillTheSamePerson($request, $oidc, $claims['sub']) => $request->user(),
                default => $this->users->for($oidc->provider, $claims['sub'], $claims),
            };

            if ($user !== null) {
                $this->domains->assertProviderSignsIn($oidc->provider, $user);
            }
        } catch (InvalidToken $exception) {
            $log->warning('Refused a sign in from the IdP.', ['provider' => $oidc->provider->name, 'reason' => $exception->getMessage()]);

            return $this->refuse($request, 'Sign in failed: '.$exception->getMessage());
        }

        if (isset($flow['link_to'])) {
            if ($user === null) {
                return $this->refuse($request, 'Connecting your account failed: it was started by someone else. Sign in and try again.');
            }

            // They can't have confirmed a password they haven't got, whatever the session says.
            if (blank($user->getAuthPassword())) {
                return $this->refuse($request, 'Connecting your account failed: it needs your password, and your account has none.');
            }

            // An address nobody verified may be someone else's, who would find this identity linked to their account.
            if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
                return $this->refuse($request, 'Connecting your account failed: verify your email address first.');
            }

            if (! $this->users->link($oidc->provider, $claims['sub'], $user)) {
                return $this->refuse($request, 'Connecting your account failed: that account, or yours, is already connected to another.');
            }
        }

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
     * A provider without an end-session endpoint, or with one that isn't
     * https outside local and testing, or a session the app's own login
     * signed in, only gets the local half.
     */
    public function logout(Request $request, OidcClients $clients): RedirectResponse
    {
        $provider = $request->session()->get('oidc.provider');
        $idToken = $request->session()->get('oidc.id_token');

        $this->sessions->forgetProviderSession($request->session());
        $this->auth->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($provider === null) {
            return $this->redirector->to($this->home());
        }

        $oidc = $clients->for($provider);

        try {
            $endSession = $oidc->endSessionEndpoint();
        } catch (ProviderUnreachable) {
            return $this->redirector->to($this->home())->with('error', 'You are signed out here, but the identity provider can’t be reached to sign you out there.');
        }

        if ($endSession === null) {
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

    /** The signed-in user who started this link, while they still are; null for anyone else. */
    private function userLinking(Request $request, string $linkTo): (Authenticatable&Model)|null
    {
        $user = $request->user();

        return $user instanceof Model && (string) $user->getAuthIdentifier() === $linkTo ? $user : null;
    }

    /**
     * Whether the user could still sign in without their identity at this
     * provider: with a password or another identity, except at an SSO
     * domain, where only the identity at its provider signs them in.
     */
    private function leavesAWayToSignIn(Authenticatable&Model $user, Provider $leaving): bool
    {
        $others = array_diff($this->users->issuersOf($user), [$leaving->issuer]);
        $required = $this->domains->providerOf($user);

        return $required === null
            ? filled($user->getAuthPassword()) || $others !== []
            : in_array($this->providers->named($required)->issuer, $others, true);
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
