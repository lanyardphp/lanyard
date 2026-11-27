import { expect, test } from '@playwright/test';
import {
    Accounts,
    type SignInPages,
    signInWhenAsked,
} from '../../conformance/sign-in';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    configureSp,
    signInOnApp,
    travel,
} from './sso';

const MAX_AGE = 15;

test.beforeAll(() =>
    configureSp('b', { OIDC_DANGER_ZONE_MAX_AGE: String(MAX_AGE) }),
);
test.afterAll(() => configureSp('b'));

/**
 * The stall the bridge met on oidcc-max-age-1 under load (a redirect slower
 * than max_age lands back on the step-up), forced here: the browser's way
 * back to the authorize endpoint arrives after max_age, once.
 */
test('the conformance bridge answers a step-up again when a slow redirect lands back on it', async ({
    page,
}) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    travel(MAX_AGE + 2);
    await page.getByRole('link', { name: 'Danger zone' }).click();
    await expect(page).toHaveURL(new RegExp(`^${IDP}/confirm`));

    let late = false;
    await page.route(
        (url) => url.origin === IDP && url.pathname.endsWith('/authorize'),
        async (route) => {
            if (!late && route.request().isNavigationRequest()) {
                late = true;
                travel(MAX_AGE + 2);
            }

            await route.continue();
        },
    );
    // The bridge runs outside Playwright Test, with its 30-second default.
    page.setDefaultTimeout(30_000);

    await signInWhenAsked(page, new Accounts([ALICE]));

    expect(late).toBe(true);
    await expect(page).toHaveURL(`${APP_B}/danger-zone`);

    // Signed out everywhere, so no later spec finds this IdP session in the
    // person's session list.
    await page.goto(APP_A);
    await page.getByRole('button', { name: 'Sign out' }).click();
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
});

/**
 * A sign-in that never sticks (a host whose guard Lanyard doesn't see, say),
 * forced here: the IdP's login form takes the password, and the authorize
 * endpoint it sends the browser on to sends it back to the form. The bridge
 * gives up on it instead of signing in for ever.
 */
test('the conformance bridge gives up on a sign-in that never sticks', async ({
    page,
}) => {
    test.setTimeout(30_000);
    let signIns = 0;
    await page.route(
        (url) => url.origin === IDP && url.pathname.endsWith('/authorize'),
        (route) =>
            route.fulfill({
                status: 302,
                headers: { Location: `${IDP}/login` },
            }),
    );
    await page.route(
        (url) => url.origin === IDP && url.pathname === '/login',
        (route) => {
            if (route.request().method() !== 'POST') {
                return route.continue();
            }

            signIns++;

            return route.fulfill({
                status: 409,
                headers: { 'X-Inertia-Location': `${IDP}/oauth/authorize` },
            });
        },
    );
    const passwordOnly: SignInPages = {
        async signIn(page, { email, password }) {
            await page.getByLabel('Work email').fill(email);
            await page.getByRole('button', { name: 'Continue' }).click();
            await page.getByLabel('Password', { exact: true }).fill(password);
            await page
                .getByRole('button', { name: 'Sign in', exact: true })
                .click();
        },
        confirm: () =>
            Promise.reject(new Error('Nothing asks for a step-up here.')),
    };
    page.setDefaultTimeout(30_000);
    await page.goto(`${IDP}/oauth/authorize`);

    await expect(
        signInWhenAsked(page, new Accounts([ALICE]), passwordOnly),
    ).rejects.toThrow(
        `Still asked to sign in on ${IDP}/login after 2 answers.`,
    );
    expect(signIns).toBe(2);
});
