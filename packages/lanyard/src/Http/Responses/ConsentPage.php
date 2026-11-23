<?php

namespace Lanyard\Http\Responses;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Lanyard\Consent\Consents;
use Lanyard\Http\Controllers\AccessRequestController;
use Lanyard\Models\Client;
use Lanyard\Scopes;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page that asks a signed-in person whether a client may have what it
 * asks for (lanyard.views.consent; Consents says when): the client's name,
 * the host of its metadata document's URL when that is its ID, the host the
 * code goes to, a warning when that is this device, the app a resource
 * belongs to, and each scope asked for, those allowed before marked as
 * such. For a first-party client on this device that didn't ask for consent
 * it is a one-click "Continue to" page instead (continue). Its form posts to
 * ConsentController with the authorize request's parameters and decision
 * approve or deny. The view's name has its default here, as a host's
 * published views array replaces the package's whole.
 */
final readonly class ConsentPage
{
    public function __construct(private Repository $config, private ResponseFactory $responses, private UrlGenerator $urls, private Scopes $scopes) {}

    /**
     * @param  Client|null  $app  the client that owns the resource asked for, if any
     * @param  list<string>  $scopes  those asked for
     * @param  list<string>  $remembered  those the person allowed before
     */
    public function show(Request $request, Client $client, ?Client $app, array $scopes, array $remembered, string $redirectUri, bool $continue): Response
    {
        return $this->responses->view($this->config->get('lanyard.views.consent', 'lanyard::consent'), [
            'appName' => $this->config->get('app.name'),
            'client' => $client,
            'clientHost' => $client->metadataDocumentHost(),
            'redirectHost' => (string) parse_url($redirectUri, PHP_URL_HOST),
            'loopback' => Consents::isLoopback($redirectUri),
            'app' => $app,
            'scopes' => array_map(fn (string $scope) => [
                'name' => $scope,
                'description' => $this->scopes->description($scope),
                'remembered' => in_array($scope, $remembered, true),
            ], $scopes),
            'continue' => $continue,
            'consentUrl' => $this->urls->route('lanyard.consent'),
            'csrfToken' => $request->session()->token(),
            'parameters' => AccessRequestController::authorizeParameters($request),
        ]);
    }
}
