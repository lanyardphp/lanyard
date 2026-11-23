<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Agents\YourAgent;
use Lanyard\Agents\YourAgents;
use Lanyard\Scopes;

class YourAgentsController extends Controller
{
    /**
     * The apps and AI agents acting for this account (Lanyard's your
     * agents), each with a button that takes it back.
     */
    public function __invoke(Request $request, YourAgents $agents, Scopes $scopes): Response
    {
        return Inertia::render('agents', [
            'agents' => array_map(fn (YourAgent $agent) => [
                'clientId' => $agent->clientId,
                'name' => $agent->name,
                'host' => $agent->host,
                'apps' => $agent->apps,
                // As the consent page words them.
                'scopes' => array_map($scopes->description(...), $agent->scopes),
                'consentedAt' => $agent->consentedAt?->format(DATE_ATOM),
                'lastUsedAt' => $agent->lastUsedAt?->format(DATE_ATOM),
            ], $agents->of((string) $request->user()->id)),
        ]);
    }
}
