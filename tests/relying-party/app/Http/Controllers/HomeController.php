<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\ProviderUnreachable;
use Symfony\Component\HttpFoundation\Response;

class HomeController
{
    /**
     * Guests are first sent to the IdP with prompt=none: with an IdP session
     * they come straight back signed in (that's the single sign-on), without
     * one they come back with login_required and see the button. While the
     * IdP can't be reached they see the button straight away.
     */
    public function __invoke(Request $request, OidcClients $clients): Response
    {
        if ($request->user() !== null || $request->session()->get('oidc.silent_failed')) {
            return $this->home($request);
        }

        try {
            return redirect()->away($clients->beginSignIn(parameters: ['prompt' => 'none'], intended: route('home')));
        } catch (ProviderUnreachable) {
            return $this->home($request);
        }
    }

    private function home(Request $request): Response
    {
        return response()->view('home', ['user' => $request->user()]);
    }
}
