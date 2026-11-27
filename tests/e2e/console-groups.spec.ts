import { randomUUID } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import { ALICE, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * The console's groups. Two-Factor User, a break-glass owner (as in
 * console-shell.spec.ts), reads the groups bin/sso-demo made and Staff's
 * page (they're in it; it gives App A), then creates a group named for
 * this run, renames it and deletes it: Activity has each change, by them.
 */
test.describe.configure({ mode: 'serial' });

const ADMIN = 'Two-Factor User';
const RUN = randomUUID().slice(0, 8);
const NAME = `qa-${RUN}`;

let page: Page;

const groups = () => page.getByRole('region', { name: 'Groups', exact: true });

test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Looking after groups',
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

test('the list shows each group with its apps; a group’s page its members and apps', async () => {
    await page.goto(`${IDP}/admin`);
    const nav = page.getByRole('navigation', { name: 'Admin' });
    await nav.getByRole('link', { name: 'Groups', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Groups');
    await expect(
        nav.getByRole('link', { name: 'Groups', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    const staff = groups().getByRole('row').filter({ hasText: 'staff' });
    await expect(staff).toContainText('App A');
    await expect(
        groups()
            .getByRole('row')
            .filter({ hasText: 'engineering' })
            .getByRole('cell')
            .nth(2),
    ).toHaveText('App B');

    await staff.getByRole('link', { name: 'Staff' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Staff');
    await expect(
        page.getByRole('region', { name: 'Assigned apps' }),
    ).toContainText('App A');
    await expect(
        page
            .getByRole('region', { name: 'Members' })
            .getByRole('link', { name: ADMIN }),
    ).toBeVisible();
});

test('an owner creates, renames and deletes a group, each in Activity', async () => {
    await page.goto(`${IDP}/admin/groups`);
    await page.getByRole('button', { name: 'New group' }).click();
    const dialog = page.getByRole('dialog', { name: 'New group' });
    await dialog.getByLabel('Display name').fill(`QA ${RUN}`);
    await dialog.getByLabel('Name', { exact: true }).fill(NAME);
    await dialog.getByRole('button', { name: 'Create group' }).click();

    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        `QA ${RUN}`,
    );
    await expect(page.getByText(`Nobody is in QA ${RUN}.`)).toBeVisible();

    await page.getByLabel('Display name').fill(`QA team ${RUN}`);
    await page.getByRole('button', { name: 'Rename' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        `QA team ${RUN}`,
    );

    await page.getByRole('button', { name: 'Delete group…' }).click();
    const confirm = page.getByRole('dialog', {
        name: `Delete QA team ${RUN}?`,
    });
    await expect(confirm).toContainText('Nobody is in it.');
    await confirm
        .getByRole('button', { name: `Delete QA team ${RUN}` })
        .click();
    await expect(page).toHaveURL(`${IDP}/admin/groups`);
    await expect(
        groups().getByRole('link', { name: `QA team ${RUN}` }),
    ).toHaveCount(0);

    await page.goto(`${IDP}/admin/activity?kind=access`);
    const activity = page.getByRole('group', {
        name: 'Activity, newest first',
    });
    for (const change of ['created', 'renamed', 'deleted']) {
        await expect(activity).toContainText(
            `Group ${change} · ${NAME} · by ${ADMIN}`,
        );
    }
});
