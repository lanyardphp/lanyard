import { expect, type Page, test } from '@playwright/test';
import { expectSignedOut } from './sso';

/**
 * The connector against Keycloak (bin/ci/providers): the relying party with
 * lanyard/connect's standard profile, its own login beside SSO, example.com
 * an SSO-required domain, and Keycloak's acr values mapped (1, signed in
 * just now: password; 0, by Keycloak's session alone: sso). Keycloak is
 * configured from tests/e2e/providers/keycloak-realm.json: the client must
 * use PKCE (S256), and has a back-channel logout URI.
 */
const RP = 'https://lanyard-rp-keycloak.test';
const KEYCLOAK = 'https://keycloak.test';
const REALM = `${KEYCLOAK}/realms/lanyard`;
const KIM = {
    username: 'kim',
    email: 'kim@example.com',
    name: 'Kim Keycloak',
    password: 'a passphrase long enough alone',
};

async function signInOnKeycloak(page: Page): Promise<void> {
    await expect(page).toHaveURL(new RegExp(`^${REALM}/`));
    await page.locator('#username').fill(KIM.username);
    await page.locator('#password').fill(KIM.password);
    await page.locator('#kc-login').click();
}

async function signInWithSso(page: Page): Promise<string> {
    await page.goto(`${RP}/login`);
    const authorize = page.waitForRequest((request) =>
        request.url().startsWith(`${REALM}/protocol/openid-connect/auth?`),
    );
    await page.getByRole('link', { name: 'Sign in with SSO' }).click();
    const url = (await authorize).url();

    await signInOnKeycloak(page);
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

    await expect(page.getByTestId('name')).toHaveText(KIM.name);
    await expect(page.getByTestId('email')).toHaveText(KIM.email);
    await expect(page.getByTestId('acr')).toHaveText('password');
    await expect(page.getByTestId('auth-time')).toBeVisible();
    await expect(page.getByTestId('stored-row')).toContainText(
        /"sub": "[0-9a-f-]{36}"/,
    );

    // Without the app's session, the home page signs in silently through
    // Keycloak's: acr 0, which the map names sso.
    await page.context().clearCookies({ domain: 'lanyard-rp-keycloak.test' });
    await page.goto(RP);
    await expect(page).toHaveURL(`${RP}/`);
    await expect(page.getByTestId('email')).toHaveText(KIM.email);
    await expect(page.getByTestId('acr')).toHaveText('sso');
});

test('signing out of the app signs out of Keycloak too (RP-initiated logout)', async ({
    page,
}) => {
    await signInWithSso(page);

    const endSession = page.waitForRequest((request) =>
        request.url().startsWith(`${REALM}/protocol/openid-connect/logout?`),
    );
    await page.getByRole('button', { name: 'Sign out' }).click();
    const url = new URL((await endSession).url());
    expect(url.searchParams.get('id_token_hint')).not.toBeNull();
    expect(url.searchParams.get('post_logout_redirect_uri')).toBe(RP);
    await expect(page).toHaveURL(`${RP}/`);

    // Keycloak's session is gone too: the home page's silent sign in comes back without one.
    await expectSignedOut(page, RP);
    await page.goto(`${RP}/sso/login`);
    await expect(page.locator('#username')).toBeVisible();
});

test('signing out at Keycloak ends the app’s session by back-channel logout', async ({
    page,
}) => {
    await signInWithSso(page);
    await expect(page.getByTestId('email')).toHaveText(KIM.email);

    await page.goto(`${REALM}/protocol/openid-connect/logout`);
    await page.locator('#kc-logout').click();
    await expect(
        page.getByRole('heading', { name: 'You are logged out' }),
    ).toBeVisible();

    await expectSignedOut(page, RP);
});

test('an address at an SSO-required domain goes straight to Keycloak', async ({
    page,
}) => {
    await page.goto(`${RP}/login`);
    await page.getByLabel('Email').fill(KIM.email);
    const authorize = page.waitForRequest((request) =>
        request.url().startsWith(`${REALM}/protocol/openid-connect/auth?`),
    );
    await page.getByRole('button', { name: 'Continue' }).click();
    expect(
        new URL((await authorize).url()).searchParams.get('login_hint'),
    ).toBe(KIM.email);

    await expect(page.locator('#username')).toHaveValue(KIM.email);
    await page.locator('#password').fill(KIM.password);
    await page.locator('#kc-login').click();

    await expect(page).toHaveURL(`${RP}/`);
    await expect(page.getByTestId('email')).toHaveText(KIM.email);
    await expect(page.getByTestId('acr')).toHaveText('password');
});
