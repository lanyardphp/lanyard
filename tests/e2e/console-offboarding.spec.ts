import { expect, test, type Page } from '@playwright/test';
import {
    ALICE,
    APP_A,
    IDP,
    SECOND,
    artisan,
    expectSignedOut,
    logOutOfIdp,
    signInOnApp,
    signInOnIdp,
} from './sso';

/**
 * Offboarding in the console. Two-Factor User, a break-glass owner (as in
 * console-shell.spec.ts), offboards Second User, who is signed in at app A:
 * app A signs them out, and the IdP refuses their password as it refuses a
 * wrong one. Then the owner lets them sign in again, which gives nothing
 * back: Staff, which gave them app A, is gone, so app A turns them away.
 * Activity has each, by the owner. Second User goes back into Staff after.
 */
test.describe.configure({ mode: 'serial' });

const ADMIN = 'Two-Factor User';

let page: Page;
let second: Page;
let secondId: string;

const activity = (on: Page) =>
    on.getByRole('group', { name: 'Activity, newest first' });

test.beforeAll(async ({ browser }) => {
    // Whatever IdP sessions earlier specs left them.
    artisan('idp', 'keyring:sign-out', SECOND.email);
    secondId = artisan(
        'idp',
        'tinker',
        '--execute',
        `echo App\\Models\\User::query()->where('email', '${SECOND.email}')->value('id');`,
    ).trim();

    page = await browser.newPage();
    second = await browser.newPage();
});

test.afterAll(async () => {
    // Second User signs in again and is back in Staff, as the seed has
    // them, whatever failed; the owner's eligibility goes back as
    // bin/sso-demo grants it.
    artisan(
        'idp',
        'tinker',
        '--execute',
        `App\\Models\\User::query()->whereKey(${secondId})->update(['disabled_at' => null]);`,
    );
    artisan('idp', 'lanyard:member', 'add', 'staff', SECOND.email);
    artisan('idp', 'keyring:sign-out', SECOND.email);
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    await logOutOfIdp(page, ADMIN);
    await page.close();
    await second.close();
});

test('an owner offboards Second User, who is signed out of app A and can’t sign in, in Activity', async () => {
    await signInOnApp(second, APP_A, SECOND);
    await expect(second.getByTestId('name')).toHaveText('Second User');
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Offboarding a leaver',
    );

    await page.goto(`${IDP}/admin/people/${secondId}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        'Second User',
    );
    await page
        .getByRole('region', { name: 'Offboard Second User' })
        .getByRole('button', { name: 'Offboard…' })
        .click();
    const dialog = page.getByRole('dialog', { name: 'Offboard Second User?' });
    await dialog.getByLabel('Reason').fill('Left the company');
    await dialog.getByRole('button', { name: 'Offboard Second User' }).click();

    await expect(
        page.getByText('Second User is offboarded and can’t sign in.'),
    ).toBeVisible();
    await expect(page.getByText(/^Can’t sign in since /)).toBeVisible();
    await expect(
        page.getByRole('region', { name: 'Let Second User sign in again' }),
    ).toBeVisible();
    await expectSignedOut(second, APP_A);

    await second.goto(`${IDP}/login`);
    await second.getByLabel('Work email').fill(SECOND.email);
    await second.getByRole('button', { name: 'Continue' }).click();
    await second.getByLabel('Password', { exact: true }).fill(SECOND.password);
    await second.getByRole('button', { name: 'Sign in', exact: true }).click();
    await expect(
        second.getByText('These credentials do not match our records.'),
    ).toBeVisible();

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(activity(page)).toContainText(
        `Person offboarded · Second User · by ${ADMIN}`,
    );
    await expect(activity(page)).toContainText(
        `Member removed · Second User · Staff · by ${ADMIN}`,
    );
});

test('the owner lets Second User sign in again, with no access back, in Activity', async () => {
    await page.goto(`${IDP}/admin/people/${secondId}`);
    await page
        .getByRole('region', { name: 'Let Second User sign in again' })
        .getByRole('button', { name: 'Let them sign in again…' })
        .click();
    await page
        .getByRole('dialog', { name: 'Let Second User sign in again?' })
        .getByRole('button', { name: 'Let them sign in' })
        .click();
    await expect(
        page.getByText('Second User can sign in again.'),
    ).toBeVisible();
    await expect(
        page.getByRole('region', { name: 'Offboard Second User' }),
    ).toBeVisible();

    await second.goto(APP_A);
    await second.getByRole('link', { name: 'Sign in' }).click();
    await signInOnIdp(second, SECOND);
    await expect(
        second.getByRole('heading', { name: 'You can’t use App A' }),
    ).toBeVisible();

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(activity(page)).toContainText(
        `Person enabled · Second User · by ${ADMIN}`,
    );
});
