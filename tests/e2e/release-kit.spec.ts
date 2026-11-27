import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import {
    APP_A as EXAMPLE,
    IDP as KIT,
    artisan,
    expectSignedOut,
    nextTotp,
    signInOnIdp,
} from './sso';

/**
 * The example app signing in to the starter kit, both as a stranger installs
 * them (bin/ci/release-e2e): the kit after its README's first run (the staff
 * group, nobody's account yet), the example app its client for staff, with
 * its own login on and OIDC_DOMAINS=example.com. The first test finishes the
 * README's first run in the browser, making the account it invites, and the
 * others sign in with it, so they run in order. TOTP codes come from the
 * kit's and the example app's test clocks (overlaid: the templates hold
 * none), moved to a fresh window instead of waiting for one.
 */
test.describe.configure({ mode: 'serial' });

const YOU = {
    email: 'you@example.com',
    password: 'a passphrase long enough alone',
    totpSecret: '',
};

/** The newest email verification link in the kit's log (MAIL_MAILER=log). */
async function verificationLink(): Promise<string> {
    const log = `${process.env.E2E_KIT_PATH ?? '/src/my-idp'}/storage/logs/laravel.log`;
    const pattern = new RegExp(
        `${KIT.replace(/[.]/g, '\\.')}/email/verify/\\d+/\\w+\\?expires=\\d+&(?:amp;)?signature=\\w+`,
        'g',
    );
    let link = '';

    await expect
        .poll(() => {
            link = (readFileSync(log, 'utf8').match(pattern) ?? [''])
                .pop()!
                .replaceAll('&amp;', '&');

            return link;
        })
        .not.toBe('');

    return link;
}

test('the README’s first run, in the browser: the invitation, registering, the emailed link, and signing in, which adds an authenticator app', async ({
    page,
}) => {
    const invitation =
        artisan('idp', 'invite', YOU.email).match(/^https:\/\/\S+/m)?.[0] ?? '';
    expect(invitation).toContain(`${KIT}/invitations/`);

    await page.goto(invitation);
    await expect(page).toHaveURL(`${KIT}/register`);
    await page.getByLabel('Name').fill('You');
    await page.getByLabel('Email address').fill(YOU.email);
    await page.getByLabel('Password', { exact: true }).fill(YOU.password);
    await page.getByLabel('Confirm password').fill(YOU.password);
    await page.getByRole('button', { name: 'Create account' }).click();
    await expect(page).toHaveURL(`${KIT}/login`);

    // The link lets this browser sign in, and signing in verifies the address.
    await page.goto(await verificationLink());
    await expect(page).toHaveURL(`${KIT}/login`);
    await page.getByLabel('Work email').fill(YOU.email);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.getByLabel('Password', { exact: true }).fill(YOU.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();

    // Everyone at the kit needs a second factor, so it asks for one first.
    await expect(page).toHaveURL(`${KIT}/settings/security`);
    await expect(
        page.getByText('Add a second factor to carry on'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Authenticator app' }).click();
    const dialog = page.getByRole('dialog');
    YOU.totpSecret = (await dialog.locator('code').textContent())?.trim() ?? '';
    await dialog
        .getByLabel('Code', { exact: true })
        .fill(nextTotp(YOU.totpSecret));
    await dialog.getByRole('button', { name: 'Confirm' }).click();
    await expect(
        page.getByRole('heading', { name: 'Save your recovery codes' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'I’ve saved these' }).click();
    await expect(
        page.getByRole('heading', { name: 'Save your recovery codes' }),
    ).toBeHidden();
    await page.goto(`${KIT}/dashboard`);
    await expect(page).toHaveURL(`${KIT}/dashboard`);

    // The README's next step, so the example app (for staff) lets them in.
    artisan('idp', 'lanyard:member', 'add', 'staff', YOU.email);
});

test('“Sign in with SSO” signs in through the kit with the password and the authenticator app, and signing out signs out of the kit too', async ({
    page,
}) => {
    await page.goto(`${EXAMPLE}/login`);
    await page.getByRole('link', { name: 'Sign in with SSO' }).click();

    await signInOnIdp(page, YOU);
    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expect(page.getByTestId('email')).toHaveText(YOU.email);
    await expect(page.getByTestId('acr')).toHaveText('aal2');

    await page.getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expectSignedOut(page, EXAMPLE);
    await page.goto(`${KIT}/dashboard`);
    await expect(page).toHaveURL(`${KIT}/login`);
});

test('an address at an SSO-required domain goes straight to the kit, which signs in with the password and the authenticator app', async ({
    page,
}) => {
    await page.goto(`${EXAMPLE}/login`);
    await page.getByLabel('Email').fill(YOU.email);
    await page.getByRole('button', { name: 'Continue' }).click();

    await signInOnIdp(page, YOU);
    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expect(page.getByTestId('email')).toHaveText(YOU.email);
    await expect(page.getByTestId('acr')).toHaveText('aal2');
});

test('any other address has the example app’s own login: registration, sign out, and the password', async ({
    page,
}) => {
    const local = {
        email: 'local@example.org',
        password: 'another passphrase long enough',
    };

    await page.goto(`${EXAMPLE}/register`);
    await page.getByLabel('Name').fill('Local Person');
    await page.getByLabel('Email').fill(local.email);
    await page.getByLabel('Password', { exact: true }).fill(local.password);
    await page.getByLabel('Password again').fill(local.password);
    await page.getByRole('button', { name: 'Register' }).click();
    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expect(page.getByTestId('email')).toHaveText(local.email);

    await page.getByRole('button', { name: 'Sign out' }).click();
    await expectSignedOut(page, EXAMPLE);

    await page.goto(`${EXAMPLE}/login`);
    await page.getByLabel('Email').fill(local.email);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.getByLabel('Password').fill(local.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await expect(page).toHaveURL(`${EXAMPLE}/`);
    await expect(page.getByTestId('email')).toHaveText(local.email);
});
