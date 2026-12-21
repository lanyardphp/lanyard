<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\WhoAmI;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/** The demo's MCP server, for agents signed in through the IdP (routes/ai.php). */
#[Name('Keyring SSO demo app')]
#[Version('1.0.0')]
#[Instructions('Acts for the person who signed the agent in at the identity provider.')]
class AppServer extends Server
{
    protected array $tools = [
        WhoAmI::class,
    ];
}
