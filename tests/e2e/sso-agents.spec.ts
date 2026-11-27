import { createHash, randomBytes } from 'node:crypto';
import {
    expect,
    test,
    type APIRequestContext,
    type APIResponse,
    type Page,
} from '@playwright/test';
import { expectBothThemes, expectSignInParts } from './helpers';
import { APP_A, IDP, SECOND, artisan, signInOnIdp, travel } from './sso';

/**
 * The demo agent: its client ID is the URL of its metadata document, which
 * the relying party serves (public/demo-agent.json) from the host
 * bin/sso-demo allows. Its redirect URI is on the loopback address, any port.
 */
const AGENT = `${APP_A}/demo-agent.json`;
const AGENT_NAME = 'Demo agent';
const CALLBACK = 'http://127.0.0.1:43123';
/** App A's MCP server, registered as its resource by bin/sso-demo. */
const MCP = `${APP_A}/mcp`;

/** App A's one tool, as an MCP client calls it (laravel/mcp answers JSON). */
function whoAmI(
    request: APIRequestContext,
    token: string,
): Promise<APIResponse> {
    return request.post(MCP, {
        headers: {
            Accept: 'application/json, text/event-stream',
            Authorization: `Bearer ${token}`,
        },
        data: {
            jsonrpc: '2.0',
            id: 1,
            method: 'tools/call',
            params: { name: 'who-am-i', arguments: {} },
        },
    });
}

/**
 * What a spec-following MCP client does, with plain fetch: app A's 401 names
 * its resource metadata, which names the IdP, whose metadata gives the
 * endpoints; then authorization code with PKCE and the resource, the person
 * signing in and allowing it in the browser, the code caught at the loopback
 * redirect. Its access token.
 */
async function connectAgent(
    page: Page,
    request: APIRequestContext,
): Promise<string> {
    const challenge = await request.post(MCP, { data: {} });
    expect(challenge.status()).toBe(401);
    const resourceMetadata = challenge
        .headers()
        ['www-authenticate'].match(/resource_metadata="([^"]+)"/)![1];
    const [issuer] = (await (await request.get(resourceMetadata)).json())
        .authorization_servers;
    const server = await (
        await request.get(`${issuer}/.well-known/oauth-authorization-server`)
    ).json();
    expect(server.client_id_metadata_document_supported).toBe(true);

    const verifier = randomBytes(32).toString('base64url');
    const redirectUri = `${CALLBACK}/callback`;
    await page.goto(
        `${server.authorization_endpoint}?${new URLSearchParams({
            response_type: 'code',
            client_id: AGENT,
            redirect_uri: redirectUri,
            scope: 'mcp:use',
            resource: MCP,
            state: 'agent-state',
            code_challenge: createHash('sha256')
                .update(verifier)
                .digest('base64url'),
            code_challenge_method: 'S256',
        })}`,
    );
    if (page.url().startsWith(`${IDP}/login`)) {
        await signInOnIdp(page, SECOND);
    }

    // Third party, and on this device: always asked.
    await expect(
        page.getByRole('heading', { name: `Allow ${AGENT_NAME}?` }),
    ).toBeVisible();
    await expect(
        page.getByText('test-relying-party.test', { exact: true }),
    ).toBeVisible();
    // Nothing listens there: the request's URL is what the agent would read.
    const sent = page.waitForRequest((request) =>
        request.url().startsWith(redirectUri),
    );
    await page.getByRole('button', { name: 'Allow' }).click();
    const callback = new URL((await sent).url()).searchParams;
    expect(callback.get('state')).toBe('agent-state');

    const token = await request.post(server.token_endpoint, {
        form: {
            grant_type: 'authorization_code',
            code: callback.get('code')!,
            redirect_uri: redirectUri,
            client_id: AGENT,
            code_verifier: verifier,
            resource: MCP,
        },
    });
    expect(token.status()).toBe(200);

    return (await token.json()).access_token;
}

/**
 * Second User, whom app A knows only through the agent here (sso-demo and
 * sso-teams count app A's users: the same subject, so the same user). App A
 * keeps an introspection answer up to 30 seconds, so the clocks move past
 * that rather than waiting. Their Staff membership comes back for the specs
 * after.
 */
test('an agent with the demo metadata document gets the consent page and calls app A’s MCP server, until revoked or access to app A goes', async ({
    page,
    request,
}) => {
    const token = await connectAgent(page, request);
    const answer = await whoAmI(request, token);
    expect(answer.status()).toBe(200);
    expect(
        JSON.parse((await answer.json()).result.content[0].text),
    ).toMatchObject({ agent: AGENT });

    await page.goto(`${IDP}/agents`);
    await expect(page.getByText(AGENT_NAME)).toBeVisible();
    await expectSignInParts(page);
    await page.getByRole('button', { name: `Revoke ${AGENT_NAME}` }).click();
    await expect(page.getByText('Nothing acts for you yet')).toBeVisible();
    travel(31);
    expect((await whoAmI(request, token)).status()).toBe(401);

    // Allowed again (asked again: the consent went with the revoke).
    const again = await connectAgent(page, request);
    expect((await whoAmI(request, again)).status()).toBe(200);

    artisan('idp', 'lanyard:member', 'remove', 'staff', SECOND.email);
    try {
        travel(31);
        expect((await whoAmI(request, again)).status()).toBe(401);
    } finally {
        artisan('idp', 'lanyard:member', 'add', 'staff', SECOND.email);
    }
});

/**
 * The consent page in both themes (expectBothThemes), for the demo agent:
 * third party and on this device, so always asked. Nothing is allowed.
 */
test('the consent page follows the system’s theme or the appearance cookie, without a script', async ({
    page,
    request,
}) => {
    const server = await (
        await request.get(`${IDP}/.well-known/oauth-authorization-server`)
    ).json();
    await page.goto(
        `${server.authorization_endpoint}?${new URLSearchParams({
            response_type: 'code',
            client_id: AGENT,
            redirect_uri: `${CALLBACK}/callback`,
            scope: 'mcp:use',
            resource: MCP,
            state: 'theme-state',
            code_challenge: createHash('sha256')
                .update(randomBytes(32).toString('base64url'))
                .digest('base64url'),
            code_challenge_method: 'S256',
        })}`,
    );
    await signInOnIdp(page, SECOND);
    await expect(
        page.getByRole('heading', { name: `Allow ${AGENT_NAME}?` }),
    ).toBeVisible();

    await expectBothThemes(page);
});
