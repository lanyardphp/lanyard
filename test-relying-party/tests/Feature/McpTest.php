<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

// App A's MCP server (routes/ai.php) with the IdP's introspection faked:
// phpunit.xml sets OIDC_ISSUER to https://idp.example and OIDC_MCP_RESOURCE
// to https://test-relying-party.test/mcp.
beforeEach(function () {
    config([
        'lanyard-connect.providers.default.issuer' => 'https://idp.example',
        'lanyard-connect.providers.default.client_id' => 'client-a',
        'lanyard-connect.providers.default.client_secret' => 'secret-a',
    ]);

    Http::fake([
        'https://idp.example/.well-known/openid-configuration' => Http::response([
            'issuer' => 'https://idp.example',
            'introspection_endpoint' => 'https://idp.example/oauth/introspect',
        ]),
        'https://idp.example/oauth/introspect' => fn (HttpRequest $request) => Http::response($request['token'] === 'agent-token' ? [
            'active' => true,
            'iss' => 'https://idp.example',
            'sub' => 'sub-alice',
            'aud' => 'https://test-relying-party.test/mcp',
            'client_id' => 'agent-1',
            'scope' => 'mcp:use',
            'iat' => now()->getTimestamp(),
            'exp' => now()->getTimestamp() + 300,
        ] : ['active' => false]),
    ]);
});

function callWhoAmI($test, ?string $token)
{
    return $test->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'who-am-i', 'arguments' => []]],
        $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

it('lets an agent call the tool as the person its token is for', function () {
    Team::query()->create(['name' => 'Platform'])->members()->attach(User::query()->create(['sub' => 'sub-alice']));

    $response = callWhoAmI($this, 'agent-token')->assertOk();

    expect(json_decode($response->json('result.content.0.text'), true))
        ->toBe(['sub' => 'sub-alice', 'teams' => ['Platform'], 'agent' => 'agent-1']);
    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://idp.example/oauth/introspect'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-a:secret-a')));
});

it('sends an agent without a valid token to the metadata naming the IdP', function () {
    callWhoAmI($this, null)->assertUnauthorized()
        // laravel/mcp's own challenge replaces the middleware's.
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    callWhoAmI($this, 'revoked-token')->assertUnauthorized();

    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('authorization_servers', ['https://idp.example'])
        ->assertJsonPath('scopes_supported', ['mcp:use']);
    $this->post('/oauth/register')->assertNotFound();
});
