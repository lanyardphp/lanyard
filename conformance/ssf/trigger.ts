/**
 * The person half of the SSF transmitter plan's CAEP interop module
 * (openid-ssf-transmitter-stream-caep-interop), run alongside the suite's
 * scripts/run-test-plan.py: once a running module has verified its stream and
 * asks for CAEP events, someone signs in to the stream's client (the code
 * redeemed with the client's secret from conformance/build/ssf/, so they have
 * a grant there) and then changes their password on another device. The IdP sends credential-change
 * for the change and session-revoked as Keyring signs the other device out.
 *
 * The same loop drives the receiver plan's modules (receiver.ts).
 *
 * Usage, from the IdP's root: NODE_EXTRA_CA_CERTS=<CA bundle> npx jiti
 * conformance/ssf/trigger.ts (bin/ci/conformance ssf runs it in the compose
 * environment's ssf-trigger service).
 */
import { createHash, randomBytes, randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';
import { expect, type Browser } from '@playwright/test';
import { artisan, IDP, signInOnIdp } from '../../tests/e2e/sso';
import { api, browserTrusting, SUITE } from '../suite';
import { driveReceiverModules } from './receiver';

/** What the module logs once it waits for the events (OIDSSFTransmitterStreamCaepInteropTest). */
const ASKED = 'Please trigger these events on the transmitter now.';

/** The plans' clients (conformance/ssf/setup.sh), by delivery method. */
const CLIENTS: Record<string, string> = {
    push: '019a9a00-0000-7000-8000-0000000c0041',
    poll: '019a9a00-0000-7000-8000-0000000c0042',
};

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/** Someone of their own, with an authenticator app, so the seeded accounts keep their passwords. */
function createPerson(): {
    email: string;
    password: string;
    totpSecret: string;
} {
    const person = {
        email: `ssf-${randomUUID()}@keyring.test`,
        password: 'password',
        totpSecret: [...randomBytes(32)]
            .map((byte) => BASE32[byte % 32])
            .join(''),
    };

    artisan(
        'idp',
        'tinker',
        '--execute',
        `$user = App\\Models\\User::factory()->create(['name' => 'SSF Person', 'email' => '${person.email}']);` +
            `Keyring\\Models\\Authenticator::factory()->totp('${person.totpSecret}')->default()->for($user, 'authenticatable')->create();`,
    );

    return person;
}

/**
 * Where the sign-in comes back to: on the suite, outside the running test's
 * paths (a request there is a failure in the test), as only the code matters.
 */
const CALLBACK = new URL('lanyard-ssf/callback', SUITE).href;

async function triggerEvents(
    browser: Browser,
    clientId: string,
    mode: string,
): Promise<void> {
    const person = createPerson();
    const callback = CALLBACK;
    const verifier = randomBytes(32).toString('base64url');
    const authorize = new URL(`${IDP}/oauth/authorize`);
    authorize.search = new URLSearchParams({
        response_type: 'code',
        client_id: clientId,
        redirect_uri: callback,
        scope: 'openid',
        state: randomUUID(),
        nonce: randomUUID(),
        code_challenge: createHash('sha256')
            .update(verifier)
            .digest('base64url'),
        code_challenge_method: 'S256',
    }).toString();

    // Signed in to the stream's client: a grant there and an IdP session with it.
    const device = await browser.newContext();
    const signIn = await device.newPage();
    await signIn.goto(authorize.href);
    await signInOnIdp(signIn, person);
    await signIn.waitForURL((url) => url.href.startsWith(callback));
    const code = new URL(signIn.url()).searchParams.get('code') ?? '';
    const { client } = JSON.parse(
        readFileSync(`conformance/build/ssf/transmitter-${mode}.json`, 'utf8'),
    ) as { client: { client_secret: string } };
    const token = await fetch(`${IDP}/oauth/token`, {
        method: 'POST',
        headers: {
            Authorization: `Basic ${Buffer.from(`${clientId}:${client.client_secret}`).toString('base64')}`,
        },
        body: new URLSearchParams({
            grant_type: 'authorization_code',
            code,
            redirect_uri: callback,
            code_verifier: verifier,
        }),
    });

    if (!token.ok) {
        throw new Error(
            `The code wasn't redeemed: ${token.status} ${await token.text()}`,
        );
    }

    // The password changed on another device, which Keyring signs out of the first.
    const other = await browser.newContext();
    const settings = await other.newPage();
    await settings.goto(`${IDP}/login`);
    await signInOnIdp(settings, person);
    await expect(settings).toHaveURL(`${IDP}/dashboard`);
    await settings.goto(`${IDP}/settings/security`);
    await settings.getByRole('button', { name: 'Change', exact: true }).click();
    await settings.getByLabel('Current password').fill(person.password);
    await settings
        .getByLabel('New password', { exact: true })
        .fill('a new passphrase long enough');
    await settings
        .getByLabel('Confirm new password')
        .fill('a new passphrase long enough');
    await settings.getByRole('button', { name: 'Save' }).click();
    await expect(settings.getByLabel('Current password')).toBeHidden();

    await other.close();
    await device.close();
}

const browser = await browserTrusting([SUITE, new URL(IDP)]);
const handled = new Set<string>();

console.log(`Waiting for CAEP interop tests on ${SUITE.href}`);

async function triggerWhereAsked(running: string[]): Promise<void> {
    for (const testId of running) {
        if (handled.has(testId)) {
            continue;
        }

        const info = (await (await api(`info/${testId}`)).json()) as {
            testName: string;
            variant?: { ssf_delivery_mode?: string };
        };
        const mode = info.variant?.ssf_delivery_mode ?? '';

        if (
            info.testName !== 'openid-ssf-transmitter-stream-caep-interop' ||
            !(mode in CLIENTS)
        ) {
            handled.add(testId);
            continue;
        }

        const log = (await (await api(`log/${testId}`)).json()) as {
            msg?: string;
        }[];

        if (log.some((entry) => entry.msg?.includes(ASKED))) {
            handled.add(testId);
            console.log(
                `${testId}: signing in to ${CLIENTS[mode]} and changing the password`,
            );
            await triggerEvents(browser, CLIENTS[mode], mode)
                .then(() => console.log(`${testId}: done`))
                .catch((error) => console.error(`${testId}: ${String(error)}`));
        }
    }
}

for (;;) {
    await (async () => {
        const running = (await (
            await api('runner/running')
        ).json()) as string[];

        await triggerWhereAsked(running);
        await driveReceiverModules(running);
    })().catch((error) => console.error(String(error)));
    await sleep(1_000);
}
