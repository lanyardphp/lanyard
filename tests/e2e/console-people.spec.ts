import { randomUUID } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import { ALICE, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * The console's people. Two-Factor User, a break-glass owner (as in
 * console-shell.spec.ts), finds people by a part of their name or email
 * address, opens their own page (signed in here with an authenticator
 * app, in Staff and Engineering) and invites an address made for this
 * run: the link is shown once, and Activity has the invitation, by them.
 */
test.describe.configure({ mode: 'serial' });

const ADMIN = 'Two-Factor User';
const INVITEE = `invitee-${randomUUID().slice(0, 8)}@example.com`;

let page: Page;

const people = () => page.getByRole('region', { name: 'People', exact: true });

async function search(text: string): Promise<void> {
    await page.getByLabel('Search people').fill(text);
    await page.getByRole('button', { name: 'Search' }).click();
    await expect(page).toHaveURL(/\/admin\/people\?q=/);
}

test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Looking after people',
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

test('search finds people by a part of their name or email address', async () => {
    await page.goto(`${IDP}/admin/people`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('People');
    await expect(
        people().getByRole('link', { name: 'Second User' }),
    ).toBeVisible();
    await expect(
        people().getByRole('link', { name: 'Demo User' }),
    ).toBeVisible();

    await search('SECOND@keyring');
    await expect(
        people().getByRole('link', { name: 'Second User' }),
    ).toBeVisible();
    await expect(people().getByRole('link', { name: 'Demo User' })).toHaveCount(
        0,
    );

    await search('two-factor');
    await expect(people().getByRole('link', { name: ADMIN })).toBeVisible();
    await expect(
        people().getByRole('link', { name: 'Second User' }),
    ).toHaveCount(0);

    await search(`nobody-${randomUUID()}`);
    await expect(people()).toHaveCount(0);
    await expect(
        page.getByText(/Nobody’s name or email address has/),
    ).toBeVisible();
});

test('a person’s page shows their groups, sign-in methods, sessions and Keyring log', async () => {
    await page.goto(`${IDP}/admin/people`);
    await search(ALICE.email);
    await people().getByRole('link', { name: ADMIN }).click();

    await expect(page.getByRole('heading', { level: 1 })).toHaveText(ADMIN);
    const groups = page.getByRole('region', { name: 'Groups' });
    await expect(groups).toContainText('Staff');
    await expect(groups).toContainText('Engineering');
    await expect(
        page.getByRole('region', { name: 'Sign-in methods' }),
    ).toContainText('Authenticator app');
    await expect(
        page.getByRole('region', { name: 'Where they’re signed in' }),
    ).toContainText('This session');
    const log = page.getByRole('region', { name: 'Keyring log' });
    await expect(log).toContainText(`on ${ADMIN}’s account`);
    await expect(log).toContainText(
        'With their password and authenticator app.',
    );
});

test('an owner invites an address: the link is shown once and the invitation is audited', async () => {
    await page.goto(`${IDP}/admin/people`);
    await page.getByRole('button', { name: 'Invite person' }).click();
    const dialog = page.getByRole('dialog', { name: 'Invite someone' });
    await dialog.getByLabel('Work email').fill(INVITEE);
    await dialog.getByRole('button', { name: 'Make the link' }).click();

    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        `An invitation for ${INVITEE}`,
    );
    const link = page.getByRole('region', { name: 'Invitation link' });
    await expect(link).toContainText(`${IDP}/`);
    await expect(link).toContainText('signature=');
    await expect(link).not.toContainText(INVITEE);
    await expect(
        link.getByRole('button', { name: /invitation link/ }),
    ).toBeVisible();

    // Reloading lands on People, without the link.
    await page.reload();
    await expect(page).toHaveURL(`${IDP}/admin/people`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('People');

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(
        page.getByRole('group', { name: 'Activity, newest first' }),
    ).toContainText(`Person invited · by ${ADMIN}`);
});
