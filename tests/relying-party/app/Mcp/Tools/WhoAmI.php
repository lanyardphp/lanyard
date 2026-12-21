<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Http\Request as HttpRequest;
use Lanyard\Connect\Http\Middleware\AuthenticateAgent;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Who this agent acts for here: their subject and teams in this app, and the agent\'s client ID.')]
class WhoAmI extends Tool
{
    public function handle(Request $request, HttpRequest $http): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Response::json([
            'sub' => $user->sub,
            'teams' => $user->teams()->orderBy('name')->pluck('name')->all(),
            'agent' => $http->attributes->get(AuthenticateAgent::AGENT)['client_id'] ?? null,
        ]);
    }
}
