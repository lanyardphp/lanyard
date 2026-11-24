<?php

use App\Mcp\Servers\AppServer;
use Lanyard\Connect\Http\Middleware\AuthenticateAgent;
use Laravel\Mcp\Facades\Mcp;

// App A's MCP server, for agents with a token bound to its resource
// (OIDC_MCP_RESOURCE, registered at the IdP with --resource). App B has none.
if (config('lanyard-connect.agents.resource') !== null) {
    // Protected resource metadata naming the IdP (config/mcp.php). No
    // registration route: laravel/mcp's needs Passport, and agents are
    // registered at the IdP.
    Mcp::oauthRoutes(registration: false);

    Mcp::web('/mcp', AppServer::class)->middleware(AuthenticateAgent::class);
}
