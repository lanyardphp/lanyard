<?php

namespace Lanyard\Http\Responses;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Lanyard\Access\AccessRequests;
use Lanyard\Http\Controllers\AccessRequestController;
use Lanyard\Http\Interactions;
use Lanyard\Models\Client;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page for a signed-in person who may not use the app they're signing
 * in to (lanyard.views.no_access), answered 403: the app's name, the way
 * back to it, and, when the app takes requests, the form to ask for access
 * (AccessRequestController) carrying the authorize request's parameters, or
 * that the person has asked and waits for a decision. The view's name has
 * its default here, as a host's published views array replaces the
 * package's whole. With a frontend of the host's own (Interactions), it
 * shows the same and answers with a reason to ask, or leave to go back.
 *
 * @internal
 */
final readonly class NoAccessPage
{
    public function __construct(private AccessRequests $accessRequests, private Repository $config, private ResponseFactory $responses, private UrlGenerator $urls, private Interactions $interactions) {}

    public function show(Request $request, Client $client, string $userId, string $backUrl): Response
    {
        $pending = $this->accessRequests->hasPending($userId, $client);
        $parameters = AccessRequestController::authorizeParameters($request);

        if ($this->interactions->haveAFrontend()) {
            return $this->interactions->hand($request, Interactions::NO_ACCESS, [
                'client' => Interactions::clientAsShown($client),
                'pending' => $pending,
                'requestable' => $client->requestable,
            ], ['parameters' => $parameters, 'back' => $backUrl], 403);
        }

        $errors = $request->session()->get('errors');
        $reason = $request->old('reason');

        return $this->responses->view($this->config->get('lanyard.views.no_access', 'lanyard::no-access'), [
            'appName' => $this->config->get('app.name'),
            'client' => $client,
            'backUrl' => $backUrl,
            'pending' => $pending,
            'requestUrl' => $this->urls->route('lanyard.access-requests'),
            'csrfToken' => $request->session()->token(),
            'parameters' => $parameters,
            'reason' => is_string($reason) ? $reason : '',
            'reasonError' => $errors instanceof ViewErrorBag ? $errors->first('reason') : '',
        ], 403);
    }
}
