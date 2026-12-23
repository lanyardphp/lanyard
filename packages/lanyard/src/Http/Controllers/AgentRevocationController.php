<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use Lanyard\Agents\YourAgents;

/**
 * POST {prefix}/agents/revoke: the host's "your agents" page's revoke button
 * (Lanyard\Agents\YourAgents), through the CSRF check every form gets. The
 * guard's signed-in person takes back one of their own agents, named by the
 * client_id in the form body (a metadata-document client's ID is a URL, so
 * not in the path); nothing in the form names whose. Whatever the answer,
 * the browser goes back to the host's agents page (lanyard.agents_path),
 * never to a URL the request gives.
 *
 * @internal
 */
final readonly class AgentRevocationController
{
    public function __construct(private Factory $auth, private Repository $config, private Redirector $redirector) {}

    public function __invoke(Request $request, YourAgents $agents): RedirectResponse
    {
        $guard = $this->config->get('lanyard.guard');
        $user = $this->auth->guard($guard)->user() ?? throw new AuthenticationException('Unauthenticated.', [$guard]);
        $back = $this->redirector->to((string) $this->config->get('lanyard.agents_path'), 303);
        $clientId = $request->post('client_id');

        try {
            $agents->withdraw((string) $user->getAuthIdentifier(), is_string($clientId) ? $clientId : '');
        } catch (ValidationException $refusal) {
            return $back->withErrors($refusal->errors());
        }

        return $back;
    }
}
