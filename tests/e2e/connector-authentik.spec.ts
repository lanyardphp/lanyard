import { expect, type Page, test } from '@playwright/test';
import { expectSignedOut } from './sso';

/**
 * The connector against authentik (bin/ci/providers): the relying party with
 * lanyard/connect's standard profile, its own login beside SSO, example.com
 * an SSO-required domain, and authentik's one acr value mapped to
 * "authentik". authentik is configured from
 * tests/e2e/providers/authentik-blueprint.yaml: an RS256 signing key, a
 * back-channel logout URI, the invalidation flow that ends authentik's
 * session, and an email mapping that vouches for the address.
 */
const RP = 'https://lanyard-rp-authentik.test';
const AUTHENTIK = 'https://authentik.test';
const ISSUER = `${AUTHENTIK}/application/o/lanyard`;
const ALEX = {
    username: 'alex',
    email: 'alex@example.com',
    name: 'Alex Authentik',
    password: 'a passphrase long enough alone',
};

async function signInOnAuthentik(
    page: Page,
    identifier: string | null = ALEX.username,
): Promise<void> {
    await expect(page).toHaveURL(new RegExp(`^${AUTHENTIK}/`));
    if (identifier !== null) {
        await page.locator('input[name="uidField"]').fill(identifier);
        await page.getByRole('button', { name: 'Log in' }).click();
    }
    // The password stage, for the person identified.
    await expect(
        page.getByRole('banner', { name: 'User information' }),
    ).toContainText(ALEX.username);
    await page.getByRole('textbox', { name: 'Password' }).fill(ALEX.password);
    await page.getByRole('button', { name: 'Continue' }).click();
}

async function signInWithSso(page: Page): Promise<string> {
    await page.goto(`${RP}/login`);
    const authorize = page.waitForRequest((request) =>
        request.url().startsWith(`${AUTHENTIK}/application/o/authorize/?`),
    );
    await page.getByRole('link', { name: 'Sign in with SSO' }).click();
    const url = (await authorize).url();

    await signInOnAuthentik(page);
    await expect(page).toHaveURL(`${RP}/`);

    return url;
}

test('signs in with the code flow and PKCE, with the ID token’s and userinfo’s claims and the acr map', async ({
    page,
}) => {
    const authorize = new URL(await signInWithSso(page));
    expect(authorize.searchParams.get('response_type')).toBe('code');
    expect(authorize.searchParams.get('code_challenge_method')).toBe('S256');
    expect(authorize.searchParams.get('code_challenge')).toMatch(/^[\w-]{43}$/);

    await expect(page.getByTestId('name')).toHaveText(ALEX.name);
    await expect(page.getByTestId('email')).toHaveText(ALEX.email);
    await expect(page.getByTestId('acr')).toHaveText('authentik');
    await expect(page.getByTestId('auth-time')).toBeVisible();
    // authentik's default subject: the user's ID, hashed.
    await expect(page.getByTestId('stored-row')).toContainText(
        /"sub": "[0-9a-f]{64}"/,
    );

    // Without the app's session, the home page signs in silently through
    // authentik's: the same acr.
    await page
        .context()
        .clearCookies({ domain: 'lanyard-rp-authentik.test' });
    await page.goto(RP);
    await expect(page).toHaveURL(`${RP}/`);
    await expect(page.getByTestId('email')).toHaveText(ALEX.email);
    await expect(page.getByTestId('acr')).toHaveText('authentik');
});

test('signing out of the app signs out of authentik too (RP-initiated logout)', async ({
    page,
}) => {
    await signInWithSso(page);

    const endSession = page.waitForRequest((request) =>
        request.url().startsWith(`${ISSUER}/end-session/?`),
    );
    await page.getByRole('button', { name: 'Sign out' }).click();
    const url = new URL((await endSession).url());
    expect(url.searchParams.get('id_token_hint')).not.toBeNull();
    expect(url.searchParams.get('post_logout_redirect_uri')).toBe(RP);
    await expect(page).toHaveURL(`${RP}/`);

    // authentik's session is gone too: the home page's silent sign in comes back without one.
    await expectSignedOut(page, RP);
    await page.goto(`${RP}/sso/login`);
    await expect(page.locator('input[name="uidField"]')).toBeVisible();
});

test('signing out at authentik ends the app’s session by back-channel logout', async ({
    page,
}) => {
    await signInWithSso(page);
    await expect(page.getByTestId('email')).toHaveText(ALEX.email);

    await page.goto(`${AUTHENTIK}/flows/-/default/invalidation/`);
    await expect(page.locator('input[name="uidField"]')).toBeVisible();

    // authentik's worker sends the logout token after the logout page has
    // answered: look again until it has arrived.
    await expect(async () => expectSignedOut(page, RP)).toPass({
        timeout: 30_000,
    });
});

test('an address at an SSO-required domain goes straight to authentik', async ({
    page,
}) => {
    await page.goto(`${RP}/login`);
    await page.getByLabel('Email').fill(ALEX.email);
    const authorize = page.waitForRequest((request) =>
        request.url().startsWith(`${AUTHENTIK}/application/o/authorize/?`),
    );
    await page.getByRole('button', { name: 'Continue' }).click();
    expect(
        new URL((await authorize).url()).searchParams.get('login_hint'),
    ).toBe(ALEX.email);

    await signInOnAuthentik(page, null);

    await expect(page).toHaveURL(`${RP}/`);
    await expect(page.getByTestId('email')).toHaveText(ALEX.email);
    await expect(page.getByTestId('acr')).toHaveText('authentik');
});
