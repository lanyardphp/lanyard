import { expect, test } from '@playwright/test';
import { APP_A, IDP, artisan, nextTotp } from './sso';

/** The seeded account without a second factor (DatabaseSeeder). */
const DEMO = { email: 'demo@keyring.test', password: 'password' };

/** Back to how the seeder left the account: only its password. */
function forgetDemoAuthenticators(): void {
    artisan(
        'idp',
        'tinker',
        '--execute',
        `Keyring\\Models\\Authenticator::query()->ownedBy(App\\Models\\User::where('email', '${DEMO.email}')->sole())->delete();`,
    );
}

/**
 * The other specs sign only ALICE and SECOND in to app A (sso-teams counts
 * its users), so app A forgets Demo User again: the shadow user with any of
 * the subjects the IdP knows them by.
 */
function forgetDemoAtAppA(): void {
    const subs = artisan(
        'idp',
        'tinker',
        '--execute',
        `echo json_encode(DB::table('lanyard_subjects')->where('user_id', (string) App\\Models\\User::where('email', '${DEMO.email}')->value('id'))->pluck('sub'));`,
    ).trim();

    artisan(
        'a',
        'tinker',
        '--execute',
        `DB::table('users')->whereIn('sub', json_decode('${subs}'))->delete();`,
    );
}

test.beforeEach(forgetDemoAuthenticators);
test.afterEach(() => {
    forgetDemoAuthenticators();
    forgetDemoAtAppA();
});

test('signing in from app A without a second factor carries on to app A once one is added', async ({
    page,
}) => {
    await page.goto(APP_A);
    await page.getByRole('link', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(new RegExp(`^${IDP}/login`));
    await page.getByLabel('Work email').fill(DEMO.email);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.getByLabel('Password', { exact: true }).fill(DEMO.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();

    // Everyone here needs a second factor, so the IdP asks for one first.
    await expect(page).toHaveURL(`${IDP}/settings/security`);
    await expect(
        page.getByText('Add a second factor to carry on'),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Authenticator app' }).click();

    const dialog = page.getByRole('dialog');
    const secret = (await dialog.locator('code').textContent())?.trim() ?? '';
    await dialog.getByLabel('Code', { exact: true }).fill(nextTotp(secret));
    await dialog.getByRole('button', { name: 'Confirm' }).click();

    await expect(
        page.getByRole('heading', { name: 'Save your recovery codes' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'I’ve saved these' }).click();

    // Straight on to app A with the same sign-in, nothing to start again.
    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByTestId('name')).toHaveText('Demo User');
    await expect(page.getByTestId('acr')).toHaveText('aal2');
});
