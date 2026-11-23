/**
 * The browser half of the OpenID conformance suite's relying-party plans, run
 * alongside its scripts/run-test-plan.py. Each test plays the identity
 * provider at {suite}/test/a/{alias}/, the issuer the relying party at
 * CONFORMANCE_RP_URL is configured with (conformance/rp/setup.sh). For every
 * test waiting for its client, this signs in on the relying party in a fresh
 * browser, signs out again when the test is about logout, and waits for the
 * test to end. Whether the relying party showed someone signed in is logged
 * per test, where conformance/results.py reads it.
 *
 * Usage, from the IdP's root: NODE_EXTRA_CA_CERTS=<CA the suite's and the
 * relying party's certificates chain to> npx jiti conformance/rp/bridge.ts
 * (bin/ci/conformance rp runs it in the compose environment's rp-bridge
 * service).
 */
import { setTimeout as sleep } from 'node:timers/promises';
import type { Page } from '@playwright/test';
import { artisan } from '../../tests/e2e/sso';
import { api, browserTrusting, hasEnded, SUITE, testInfo } from '../suite';

const RP = new URL(
    process.env.CONFORMANCE_RP_URL ?? 'https://keyring-sso-rp.test',
);
const browser = await browserTrusting([SUITE, RP]);
const driven = new Set<string>();

async function untilEnded(testId: string): Promise<string> {
    for (let attempt = 0; attempt < 120; attempt++) {
        const info = await testInfo(testId);

        if (hasEnded(info)) {
            return info.status;
        }

        await sleep(500);
    }

    return 'still running after a minute';
}

const SIGNED_IN = 'signed in';

/**
 * Where "Sign in" leads, and whether the relying party signed someone in.
 * The home page would first try a silent sign-in (prompt=none), and the
 * suite answers that like any other.
 */
async function signIn(page: Page): Promise<string> {
    await page.goto(new URL('/login', RP).href);

    if (await page.getByRole('button', { name: 'Sign out' }).isVisible()) {
        return SIGNED_IN;
    }

    const error = page.getByRole('alert');

    if (await error.isVisible()) {
        return `not signed in: ${await error.innerText()}`;
    }

    return `not signed in, on ${page.url()}`;
}

/**
 * The suite fails a test that gets a request after it ended, and the browser
 * would send some: the authorization request after a test that ends once the
 * discovery document is fetched, and the relying party's silent sign-in on
 * the page a logout lands on (the suite keeps no session to say no to it).
 * Chromium's own interception, because Playwright's routes don't see the
 * requests a redirect leads to.
 */
async function stopRequestsAfterTheEnd(
    page: Page,
    testId: string,
): Promise<void> {
    const cdp = await page.context().newCDPSession(page);

    cdp.on('Fetch.requestPaused', ({ requestId, request }) => {
        void testInfo(testId)
            .then((info) =>
                hasEnded(info)
                    ? cdp.send('Fetch.failRequest', {
                          requestId,
                          errorReason: 'BlockedByClient',
                      })
                    : cdp.send('Fetch.continueRequest', { requestId }),
            )
            .catch((error) =>
                console.error(`${testId}: ${request.url}: ${String(error)}`),
            );
    });
    await cdp.send('Fetch.enable', {
        patterns: [{ urlPattern: `${SUITE.href}test/a/*` }],
    });
}

/**
 * One test, from a fresh relying party: its cache cleared, so it reads this
 * test's discovery document and keys rather than the last test's (every test
 * publishes its own at the same issuer), and a new browser.
 */
async function drive(testId: string, testName: string): Promise<void> {
    artisan('a', 'cache:clear', '--env=conformance');
    const context = await browser.newContext();
    const page = await context.newPage();
    await stopRequestsAfterTheEnd(page, testId);

    const outcome = await signIn(page).catch(
        (error) => `not signed in: ${String(error)}`,
    );
    // The line conformance/results.py reads.
    console.log(`${testId} ${testName}, the app: ${outcome}`);

    if (testName.includes('logout') && outcome === SIGNED_IN) {
        await page
            .getByRole('button', { name: 'Sign out' })
            .click()
            .catch((error) =>
                console.error(`${testId} ${testName}: ${String(error)}`),
            );
    }

    console.log(
        `${testId} ${testName}: ${await untilEnded(testId)}, the browser on ${page.url()}`,
    );
    await context.close();
}

async function driveWaitingTests(): Promise<void> {
    const running = (await (await api('runner/running')).json()) as string[];

    for (const testId of running.filter((id) => !driven.has(id))) {
        const { status, testName } = await testInfo(testId);

        if (status !== 'WAITING') {
            continue;
        }

        driven.add(testId);
        await drive(testId, testName);
    }
}

console.log(`Signing in on ${RP.href} for the tests on ${SUITE.href}`);

for (;;) {
    // A suite that restarts mid-run is waited for, not given up on.
    await driveWaitingTests().catch((error) => console.error(String(error)));
    await sleep(1_000);
}
