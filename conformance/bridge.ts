/**
 * The browser half of the OpenID conformance suite's OP plans, run alongside
 * its scripts/run-test-plan.py: opens every URL a running test wants visited
 * in one browser context (so the IdP session carries over between tests,
 * unless a test asks for its cookies to be removed), signs in whenever the
 * IdP asks, and gives a test waiting for a screenshot of an IdP page (the
 * re-authentication, an error, a logout confirmation) one, which ends it in
 * REVIEW for a person to check.
 *
 * Usage, from the IdP's root: NODE_EXTRA_CA_CERTS=<CA bundle the suite's and
 * the IdP's certificates chain to> npx jiti conformance/bridge.ts
 * (bin/ci/conformance runs it in the compose environment's bridge service).
 * It answers the starter's sign-in pages, or with CONFORMANCE_HOST=breeze a
 * Breeze app's (bin/ci/conformance laravel, with E2E_IDP_URL its URL).
 */
import { readFileSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';
import type { BrowserContext, Page } from '@playwright/test';
import { IDP } from '../tests/e2e/sso';
import {
    Accounts,
    breezePages,
    keyringPages,
    signInWhenAsked,
} from './sign-in';
import { api, browserTrusting, hasEnded, SUITE, testInfo } from './suite';

interface BrowserUrl {
    url: string;
    method: 'GET' | 'POST';
}

/** The suite lists finished tests as running too, until they're cleaned up. */
const finished = new Set<string>();

/**
 * The URLs a test waiting for the browser still wants visited. A finished
 * test's leftovers (a logout, say) would disturb the next test. Its status
 * has them with the HTTP method to use; /api/runner/browser/{id} only lists
 * them as GETs.
 */
async function urlsToVisit(testId: string): Promise<BrowserUrl[]> {
    const info = await testInfo(testId);

    if (hasEnded(info)) {
        finished.add(testId);
    }

    if (info.status !== 'WAITING') {
        return [];
    }

    const response = await api(`runner/${testId}`);

    if (response.status === 404) {
        return [];
    }

    const runner = (await response.json()) as {
        browser?: { urlsWithMethod: BrowserUrl[] };
    };

    return runner.browser?.urlsWithMethod ?? [];
}

/**
 * What a person running the test does first when its summary asks for it:
 * "Please remove any cookies you may have received from the OpenID Provider
 * before proceeding" (a fresh login page, or prompt=none without a session).
 */
async function prepareFor(
    context: BrowserContext,
    testId: string,
): Promise<void> {
    const { summary } = await testInfo(testId);

    if (!summary?.includes('remove any cookies')) {
        return;
    }

    await context.clearCookies({ domain: new URL(IDP).hostname });
    console.log(`${testId}: signed out of the IdP, as the test asks`);
}

/** A POST is sent as a form, built from the URL's query, as the suite's own page does. */
async function open(page: Page, { url, method }: BrowserUrl): Promise<void> {
    if (method === 'GET') {
        await page.goto(url);

        return;
    }

    const { origin, pathname, searchParams } = new URL(url);
    await page.goto('about:blank');
    await Promise.all([
        page.waitForURL((current) => current.protocol !== 'about:'),
        page.evaluate(
            ([action, fields]) => {
                const form = document.createElement('form');
                form.method = 'post';
                form.action = action;

                for (const [name, value] of fields) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.append(input);
                }

                document.body.append(form);
                form.submit();
            },
            [`${origin}${pathname}`, [...searchParams]] as const,
        ),
    ]);
}

/**
 * The accounts conformance/setup.sh seeds (conformance/accounts.json, each
 * with the password "password"), one per IdP session. The suite's own clock
 * checks the tokens, so moving the IdP's clock forward (nextTotp() does when
 * it must) has to stay small: well inside the five minutes the suite allows
 * an iat or auth_time to be ahead of it.
 */
const accounts = new Accounts(
    (
        JSON.parse(readFileSync('conformance/accounts.json', 'utf8')) as {
            email: string;
            totpSecret: string;
        }[]
    ).map((account) => ({ ...account, password: 'password' })),
);

const pages =
    process.env.CONFORMANCE_HOST === 'breeze' ? breezePages : keyringPages;

/**
 * Fills the test's open screenshot placeholders with the IdP page the
 * browser shows: the re-authentication prompt=login and max_age ask for, an
 * error page, a logout confirmation.
 */
async function uploadScreenshot(page: Page, testId: string): Promise<void> {
    if (new URL(page.url()).origin !== IDP) {
        return;
    }

    const entries = (await (await api(`log/${testId}/images`)).json()) as {
        upload?: string;
    }[];
    const placeholders = entries.flatMap(({ upload }) => upload ?? []);

    if (placeholders.length === 0) {
        return;
    }

    const image = await page.screenshot({ type: 'jpeg', quality: 70 });

    for (const placeholder of placeholders) {
        await api(`log/${testId}/images/${placeholder}`, {
            method: 'POST',
            headers: { 'Content-Type': 'text/plain' },
            body: `data:image/jpeg;base64,${image.toString('base64')}`,
        });
    }

    console.log(`${testId}: screenshot of ${page.url()} uploaded`);
}

async function visit(
    context: BrowserContext,
    testId: string,
    target: BrowserUrl,
): Promise<void> {
    console.log(`${testId}: ${target.method} ${target.url}`);
    const page = await context.newPage();

    try {
        await open(page, target);
        await page.waitForLoadState('networkidle');
        await uploadScreenshot(page, testId);
        await signInWhenAsked(page, accounts, pages);
        await page.waitForLoadState('networkidle');
        await uploadScreenshot(page, testId);
        await api(
            `runner/browser/${testId}/visit?url=${encodeURIComponent(target.url)}`,
            { method: 'POST' },
        );
    } catch (error) {
        console.error(`${testId}: ${String(error)}`);
    } finally {
        await page.close();
    }
}

const browser = await browserTrusting([SUITE, new URL(IDP)]);
const context = await browser.newContext();
const started = new Set<string>();
const visited = new Set<string>();

console.log(`Waiting for tests on ${SUITE.href}`);

async function visitWaitingUrls(): Promise<void> {
    const running = (await (await api('runner/running')).json()) as string[];

    for (const testId of running.filter((id) => !finished.has(id))) {
        for (const target of await urlsToVisit(testId)) {
            if (visited.has(`${testId} ${target.url}`)) {
                continue;
            }

            visited.add(`${testId} ${target.url}`);

            if (!started.has(testId)) {
                started.add(testId);
                await prepareFor(context, testId);
            }

            await visit(context, testId, target);
        }
    }
}

for (;;) {
    // A suite that restarts mid-run is waited for, not given up on.
    await visitWaitingUrls().catch((error) => console.error(String(error)));
    await sleep(1_000);
}
