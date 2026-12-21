import { randomUUID } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import { ALICE, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * One app in the console, from registering it to retiring it: its secret
 * shown once, its sign-in settings and who may use it, a new secret with
 * the old one kept for an hour, and retiring it. Each change shows on its
 * Activity tab, made by Two-Factor User, a break-glass owner throughout
 * (lanyard:break-glass), as in console-shell.spec.ts.
 */
test.describe.configure({ mode: 'serial' });

const BILLING = `Billing ${randomUUID().slice(0, 8)}`;
const ADMIN = 'Two-Factor User';

let page: Page;
let clientId: string;
let firstSecret: string;

test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Looking after an app',
    );
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, for the specs after.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    await logOutOfIdp(page, ADMIN);
    await page.close();
});

/** Whether the IdP takes this secret for the app, asked from the shell. */
function secretWorks(secret: string): boolean {
    return artisan(
        'idp',
        'tinker',
        '--execute',
        `$client = Lanyard\\Models\\Client::query()->findOrFail('${clientId}');` +
            `echo app(Lanyard\\Clients\\Clients::class)->authenticates($client, '${secret}') ? 'works' : 'refused';`,
    ).includes('works');
}

/** The secret on the page that shows it once. */
async function shownSecret(): Promise<string> {
    const value = page
        .getByRole('region', { name: 'Credentials' })
        .locator('dd')
        .filter({
            has: page.getByRole('button', { name: 'Copy client secret' }),
        })
        .locator('span')
        .first();

    return (await value.textContent()) ?? '';
}

/** The app's Activity tab has a row of this change, made by Two-Factor User. */
async function expectAudited(action: string): Promise<void> {
    await page
        .getByRole('navigation', { name: `${BILLING} sections` })
        .getByRole('link', { name: 'Activity' })
        .click();
    const rows = page
        .getByRole('region', { name: `Activity of ${BILLING}` })
        .locator('tbody tr');

    await expect(
        rows.filter({ hasText: action }).filter({ hasText: ADMIN }),
    ).not.toHaveCount(0);
}

test('registering an app shows its secret once, and its page never again', async () => {
    await page.goto(`${IDP}/admin/apps`);
    await page.getByRole('link', { name: 'Add app' }).click();
    await page.getByLabel('Name').fill(BILLING);
    await page
        .getByLabel('Redirect URIs')
        .fill('https://billing.example/callback');
    await page
        .getByLabel('Back-channel logout URI (optional)')
        .fill('https://billing.example/backchannel');
    await page.getByRole('checkbox', { name: 'Ask people to consent' }).click();
    await page.getByRole('button', { name: 'Register app' }).click();

    await expect(
        page.getByRole('heading', {
            level: 1,
            name: `${BILLING} is registered`,
        }),
    ).toBeVisible();
    firstSecret = await shownSecret();
    clientId = new URL(page.url()).pathname.split('/').pop() ?? '';
    expect(firstSecret).toMatch(/^[A-Za-z0-9]{48}$/);
    expect(secretWorks(firstSecret)).toBe(true);

    await page.reload();

    await expect(
        page.getByRole('heading', { level: 1, name: BILLING }),
    ).toBeVisible();
    await expect(page.getByText(firstSecret)).toHaveCount(0);
    await expect(
        page.getByRole('region', { name: 'Credentials' }).getByText(clientId),
    ).toBeVisible();
    await expectAudited('App registered');
});

test('its sign-in settings and who may use it change, each audited', async () => {
    const sections = page.getByRole('navigation', {
        name: `${BILLING} sections`,
    });
    await sections.getByRole('link', { name: 'Sign-in' }).click();
    await page.getByLabel('Minimum level').selectOption('aal2');
    await page.getByRole('checkbox', { name: 'Apply now' }).click();
    await page.getByRole('checkbox', { name: 'Refresh tokens' }).click();
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(
        page.getByText(`Saved, and nobody signed out of ${BILLING}.`),
    ).toBeVisible();
    await expect(page.getByLabel('Minimum level')).toHaveValue('aal2');
    await expect(
        page.getByRole('checkbox', { name: 'Refresh tokens' }),
    ).toBeChecked();
    await expectAudited('App minimum set');
    await expectAudited('App settings changed');

    await sections.getByRole('link', { name: 'Access' }).click();
    await page.getByRole('radio', { name: /^Everyone/ }).check();
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByText('Saved.')).toBeVisible();
    await expect(
        page
            .getByRole('region', { name: 'Who has access' })
            .getByText(`Everyone may use ${BILLING}.`),
    ).toBeVisible();
    await expectAudited('App access set');
});

test('a new secret is shown once, and the old one keeps working for the hour asked', async () => {
    await page
        .getByRole('navigation', { name: `${BILLING} sections` })
        .getByRole('link', { name: 'Overview' })
        .click();
    await page.getByRole('button', { name: 'Make a new secret…' }).click();
    const dialog = page.getByRole('dialog', {
        name: `Make a new secret for ${BILLING}?`,
    });
    await dialog.getByLabel('The current secret').selectOption('1');
    await dialog.getByRole('button', { name: 'Make a new secret' }).click();

    await expect(
        page.getByRole('heading', {
            level: 1,
            name: `A new secret for ${BILLING}`,
        }),
    ).toBeVisible();
    const secret = await shownSecret();
    expect(secret).not.toBe(firstSecret);
    await expect(
        page.getByText('The secret it replaces keeps working until'),
    ).toBeVisible();
    expect(secretWorks(secret)).toBe(true);
    expect(secretWorks(firstSecret)).toBe(true);

    await page.getByRole('link', { name: 'Done' }).click();

    await expect(page).toHaveURL(`${IDP}/admin/apps/${clientId}`);
    await expect(page.getByText(secret)).toHaveCount(0);
    await expectAudited('App secret rotated');
});

test('retiring it says what it ends, and it signs nobody in again', async () => {
    await page
        .getByRole('navigation', { name: `${BILLING} sections` })
        .getByRole('link', { name: 'Overview' })
        .click();
    await page.getByRole('button', { name: 'Retire app…' }).click();
    const dialog = page.getByRole('dialog', { name: `Retire ${BILLING}?` });
    await expect(
        dialog.getByText(
            `Everyone signed in to ${BILLING} is signed out, its tokens stop working`,
        ),
    ).toBeVisible();
    await dialog.getByRole('button', { name: `Retire ${BILLING}` }).click();

    await expect(page.getByText(`${BILLING} is retired.`)).toBeVisible();
    await expect(page.getByText(`${BILLING} is retired since`)).toBeVisible();
    await expect(page.getByRole('button', { name: 'Retire app…' })).toHaveCount(
        0,
    );
    expect(
        artisan(
            'idp',
            'tinker',
            '--execute',
            `echo app(Lanyard\\Clients\\Clients::class)->find('${clientId}') === null ? 'gone' : 'still there';`,
        ),
    ).toContain('gone');
    await expectAudited('App retired');
});
