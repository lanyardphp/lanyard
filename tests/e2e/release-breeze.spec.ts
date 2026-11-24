import { expect, test } from '@playwright/test';
import { APP_B as EXAMPLE, expectSignedOut } from './sso';

/**
 * The example app signing in to a fresh Breeze app with Lanyard, both as a
 * stranger installs them (bin/ci/release-e2e): the Breeze app after
 * packages/laravel/README.md's install, the example app its client for
 * everyone with an account there, configured by connect's OIDC_* variables
 * alone.
 */
const BREEZE = process.env.E2E_BREEZE_URL ?? 'https://lanyard-breeze.test';

test('the example app signs in through the Breeze app’s own login, and signing out there signs it out by back-channel logout', async ({
    page,
}) => {
    const person = {
        name: 'Breeze Person',
        email: 'person@example.net',
        password: 'a passphrase long enough alone',
    };

    // An account at the Breeze app, from its own registration.
    await page.goto(`${BREEZE}/register`);
    await page.getByLabel('Name').fill(person.name);
    await page.getByLabel('Email').fill(person.email);
    await page.getByLabel('Password', { exact: true }).fill(person.password);
    await page.getByLabel('Confirm Password').fill(person.password);
    await page.getByRole('button', { name: 'Register' }).click();
    await expect(page).toHaveURL(`${BREEZE}/dashboard`);
    await page.context().clearCookies();

    await page.goto(`${EXAMPLE}/login`);
    await page.getByRole('link', { name: 'Sign in with SSO' }).click();
    await expect(page).toHaveURL(`${BREEZE}/login`);
    await page.getByLabel('Email').fill(person.email);
    await page.getByLabel('Password').fill(person.password);
    await page.getByRole('button', { name: 'Log in' }).click();

    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expect(page.getByTestId('email')).toHaveText(person.email);
    await expect(page.getByTestId('acr')).toHaveText('aal1');

    // Signing out of the Breeze app sends the example app a logout token,
    // which ends its session there.
    await page.goto(`${BREEZE}/dashboard`);
    await page.getByRole('button', { name: person.name }).click();
    await page.getByRole('link', { name: 'Log Out' }).click();
    await expect(page).toHaveURL(`${BREEZE}/`);
    await expectSignedOut(page, EXAMPLE);
});
