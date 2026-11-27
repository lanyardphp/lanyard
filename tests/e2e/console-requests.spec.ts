import { randomUUID } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import {
    ALICE,
    IDP,
    SECOND,
    artisan,
    logOutOfIdp,
    serverNow,
    signInOnIdp,
} from './sso';

/**
 * Access requests in the console. An app registered for this run takes
 * requests, and Demo User and Second User ask for it (from the shell). An
 * access admin over app A only, Second User, sees the waiting requests and
 * may decide neither. Two-Factor User, a break-glass owner (as in
 * console-shell.spec.ts), approves Demo User's until a day and declines
 * Second User's; the access then ends soon, and Extend gives it a later
 * end. Each change shows on the app's Activity tab, made by Two-Factor User.
 */
test.describe.configure({ mode: 'serial' });

const PAYROLL = `Payroll ${randomUUID().slice(0, 8)}`;
const ADMIN = 'Two-Factor User';
/** App A as bin/sso-demo registers it. */
const APP_A_ID = '019a9a00-0000-7000-8000-00000000000a';

let page: Page;
let clientId: string;

/** A day the servers' clock reaches in this many days, as a date input writes it in the browser's zone. */
function inDays(days: number): string {
    const day = new Date(serverNow() + days * 86_400_000);

    return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

const card = (person: string) =>
    page.getByRole('article', { name: `${person} asks for ${PAYROLL}` });

const chip = (name: string) =>
    page
        .getByRole('navigation', { name: 'Filter requests' })
        .getByRole('link', { name: new RegExp(`^${name} \\d+$`) });

test.beforeAll(async ({ browser }) => {
    artisan(
        'idp',
        'lanyard:client',
        PAYROLL,
        '--redirect-uri=https://payroll.example/callback',
        '--no-interaction',
    );
    clientId = artisan(
        'idp',
        'tinker',
        '--execute',
        `$client = Lanyard\\Models\\Client::query()->where('name', '${PAYROLL}')->sole();` +
            `$requests = app(Lanyard\\Access\\AccessRequests::class);` +
            `$requests->setRequestable($client, true, null);` +
            `$people = App\\Models\\User::query()->pluck('id', 'email');` +
            `$requests->request((string) $people['demo@keyring.test'], $client->id, 'Covering the December run');` +
            `$requests->request((string) $people['${SECOND.email}'], $client->id, 'Need to see the Q4 invoices');` +
            `echo $client->id;`,
    ).trim();

    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Deciding access requests',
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

/** The app's Activity tab has a row of this change, made by Two-Factor User. */
async function expectAudited(action: string): Promise<void> {
    await page.goto(`${IDP}/admin/apps/${clientId}?tab=activity`);
    const rows = page
        .getByRole('region', { name: `Activity of ${PAYROLL}` })
        .locator('tbody tr');

    await expect(
        rows.filter({ hasText: action }).filter({ hasText: ADMIN }),
    ).not.toHaveCount(0);
}

test('an access admin over another app sees the requests and may decide neither', async ({
    browser,
}) => {
    artisan(
        'idp',
        'lanyard:admin',
        'grant',
        SECOND.email,
        'access-admin',
        `--client=${APP_A_ID}`,
    );
    artisan(
        'idp',
        'tinker',
        '--execute',
        `app(Lanyard\\Admin\\AdminRoles::class)->activate((string) App\\Models\\User::query()->where('email', '${SECOND.email}')->value('id'), Lanyard\\Admin\\Role::AccessAdmin, Lanyard\\Admin\\RoleScope::client('${APP_A_ID}'), 15, 'Looking after app A');`,
    );
    const second = await browser.newPage();

    try {
        await second.goto(`${IDP}/login`);
        await signInOnIdp(second, SECOND);
        await expect(second).toHaveURL(`${IDP}/dashboard`);
        await second.goto(`${IDP}/admin/requests`);

        const demo = second.getByRole('article', {
            name: `Demo User asks for ${PAYROLL}`,
        });
        await expect(demo).toBeVisible();
        await expect(demo.getByText('Covering the December run')).toBeVisible();
        await expect(
            demo.getByText(`An access admin for ${PAYROLL} decides this one.`),
        ).toBeVisible();
        await expect(demo.getByRole('button')).toHaveCount(0);
        await expect(
            second
                .getByRole('article', {
                    name: `Second User asks for ${PAYROLL}`,
                })
                .getByRole('button'),
        ).toHaveCount(0);
    } finally {
        artisan(
            'idp',
            'lanyard:admin',
            'revoke',
            SECOND.email,
            'access-admin',
            `--client=${APP_A_ID}`,
        );
        await logOutOfIdp(second, 'Second User');
        await second.close();
    }
});

test('an owner approves one request until a day and declines the other, each audited', async () => {
    await page.goto(`${IDP}/admin/requests`);
    await expect(chip('Waiting')).toHaveAttribute('aria-current', 'page');
    const demo = card('Demo User');
    await expect(demo.getByText('Covering the December run')).toBeVisible();
    await expect(
        demo.getByText(new RegExp(`^${PAYROLL} needs aal1, Demo has `)),
    ).toBeVisible();

    await demo.getByLabel('Until (optional)').fill(inDays(10));
    await demo.getByRole('button', { name: 'Approve' }).click();

    await expect(page.getByText(`Demo User may use ${PAYROLL}.`)).toBeVisible();
    await expect(demo).toHaveCount(0);

    await card('Second User').getByRole('button', { name: 'Decline' }).click();

    await expect(
        page.getByText('Declined. Second User may ask again.'),
    ).toBeVisible();
    await expect(card('Second User')).toHaveCount(0);

    await chip('Approved').click();
    await expect(chip('Approved')).toHaveAttribute('aria-current', 'page');
    await expect(
        card('Demo User').getByText(`Approved by ${ADMIN}`),
    ).toBeVisible();

    await chip('Declined').click();
    await expect(
        card('Second User').getByText(`Declined by ${ADMIN}`),
    ).toBeVisible();

    await expectAudited('Request approved');
    await expectAudited('Request denied');
});

test('the approved access ends soon, and Extend gives it a later end', async () => {
    await page.goto(`${IDP}/admin/requests`);
    const row = page
        .getByRole('region', { name: 'Access ending soon' })
        .locator('tbody tr')
        .filter({ hasText: 'Demo User' })
        .filter({ hasText: PAYROLL });
    await expect(row).toContainText(ADMIN);
    await expect(row).toContainText('Covering the December run');
    const ends = await row.locator('td').nth(4).textContent();

    await row.getByRole('button', { name: 'Extend' }).click();
    const dialog = page.getByRole('dialog', {
        name: `Extend Demo User’s access to ${PAYROLL}?`,
    });
    await dialog.getByLabel('Until').fill(inDays(20));
    await dialog.getByRole('button', { name: 'Extend' }).click();

    await expect(
        page.getByText(`Demo User’s access to ${PAYROLL} is extended.`),
    ).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await expect(row.locator('td').nth(4)).not.toHaveText(ends ?? '');
    await expectAudited('Assignment expiry set');
});
