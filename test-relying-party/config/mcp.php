<?php

// laravel/mcp's other settings keep their defaults (vendor/laravel/mcp/config/mcp.php).
return [
    // The protected resource metadata's authorization server: the IdP.
    'authorization_server' => env('OIDC_ISSUER'),
];
