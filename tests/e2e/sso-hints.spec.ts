import { expect, test } from '@playwright/test';
import { ALICE, APP_A, answerTotp, IDP } from './sso';

test('an authorize request with a login_hint starts the login form with that email', async ({
    page,
}) => {
    // App A's own sign-in request (state, nonce and PKCE in its session),
    // with a login_hint added, as an app that asked for the address first would.
    const start = await page.request.get(`${APP_A}/login`, { maxRedirects: 0 });
    const authorize = new URL(start.headers().location);
    authorize.searchParams.set('login_hint', ALICE.email);

    await page.goto(authorize.toString());

    await expect(page).toHaveURL(new RegExp(`^${IDP}/login`));
    await expect(page.getByLabel('Work email')).toHaveValue(ALICE.email);

    await page.getByLabel('Password', { exact: true }).fill(ALICE.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await answerTotp(page, ALICE.totpSecret);

    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
});
