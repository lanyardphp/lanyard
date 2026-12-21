import { randomUUID } from 'node:crypto';
import { expect, test, type Locator, type Page } from '@playwright/test';
import { ALICE, APP_A, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * The console's apps list and Agents. Beside bin/sso-demo's app A and app
 * B, this registers a public app and an app it retires, each named for this
 * run, and has the IdP fetch the demo agent's metadata document, so every
 * chip has an app of its own whatever ran before. Two-Factor User is a
 * break-glass owner throughout (lanyard:break-glass), as in
 * console-shell.spec.ts.
 */
test.describe.configure({ mode: 'serial' });

const RUN = randomUUID().slice(0, 8);
// Not "Phone app ${RUN}": a run ID starting with a or b would make that row
// match the filters for App A and App B too, since hasText ignores case.
const PHONE = `Phone ${RUN}`;
const INTRANET = `Old intranet ${RUN}`;
const AGENT = `${APP_A}/demo-agent.json`;

let page: Page;

test.beforeAll(async ({ browser }) => {
    artisan(
        'idp',
        'lanyard:client',
        PHONE,
        '--public',
        '--redirect-uri=http://127.0.0.1/callback',
        '--no-interaction',
    );
    artisan(
        'idp',
        'lanyard:client',
        INTRANET,
        '--redirect-uri=https://intranet.example/callback',
        '--no-interaction',
    );
    artisan(
        'idp',
        'tinker',
        '--execute',
        `$clients = app(Lanyard\\Clients\\Clients::class);` +
            `$clients->retire(Lanyard\\Models\\Client::query()->where('name', '${INTRANET}')->sole());` +
            `$clients->find('${AGENT}') ?? throw new RuntimeException('The demo agent was not fetched.');`,
    );

    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Looking through the apps',
    );
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, for the specs after.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    await logOutOfIdp(page, 'Two-Factor User');
    await page.close();
});

const table = () => page.getByRole('region', { name: 'Apps' });
const rows = () => table().locator('tbody tr');
const column = (n: number) => rows().locator(`td:nth-child(${n})`);
const chip = (name: string) =>
    page
        .getByRole('navigation', { name: 'Filter apps' })
        .getByRole('link', { name: new RegExp(`^${name} \\d+$`) });

/** As many rows as the chip counts, and the chip marked as the one open. */
async function expectChipOpen(link: Locator): Promise<void> {
    await expect(link).toHaveAttribute('aria-current', 'page');
    const count = Number(await link.locator('span').textContent());
    await expect(rows()).toHaveCount(count);
}

test('Apps lists every app, with the requests waiting and the signing key', async () => {
    await page.goto(`${IDP}/admin`);
    const nav = page.getByRole('navigation', { name: 'Admin' });
    await nav.getByRole('link', { name: 'Apps', exact: true }).click();

    await expect(page).toHaveURL(`${IDP}/admin/apps`);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Apps' }),
    ).toBeVisible();
    await expect(
        nav.getByRole('link', { name: 'Apps', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    await expect(
        nav.getByRole('link', { name: 'Overview' }),
    ).not.toHaveAttribute('aria-current');
    await expectChipOpen(chip('All'));
    for (const name of ['App A', 'App B', PHONE, INTRANET, 'Demo agent']) {
        await expect(rows().filter({ hasText: name })).toHaveCount(1);
    }
    await expect(
        page.getByRole('region', { name: 'Waiting for you' }),
    ).toBeVisible();
    const key = page.getByRole('region', { name: 'Signing key' });
    await expect(key.getByText('Current')).toBeVisible();
    await expect(
        key.getByText('php artisan lanyard:keys:rotate'),
    ).toBeVisible();
});

test('the Confidential chip lists only confidential apps', async () => {
    await chip('Confidential').click();

    await expect(page).toHaveURL(`${IDP}/admin/apps?kind=confidential`);
    await expectChipOpen(chip('Confidential'));
    await expect(rows().filter({ hasText: 'App A' })).toHaveCount(1);
    await expect(rows().filter({ hasText: 'App B' })).toHaveCount(1);
    await expect(rows().filter({ hasText: INTRANET })).toHaveCount(0);
    for (const kind of await column(3).allTextContents()) {
        expect(kind).toBe('Confidential');
    }
});

test('the Public, with PKCE chip lists only public apps', async () => {
    await chip('Public, with PKCE').click();

    await expect(page).toHaveURL(`${IDP}/admin/apps?kind=public`);
    await expectChipOpen(chip('Public, with PKCE'));
    await expect(rows().filter({ hasText: PHONE })).toHaveCount(1);
    for (const kind of await column(3).allTextContents()) {
        expect(kind).toBe('Public, with PKCE');
    }
});

test('the Metadata document chip lists only agents, asked per person', async () => {
    await chip('Metadata document').click();

    await expect(page).toHaveURL(`${IDP}/admin/apps?kind=metadata-document`);
    await expectChipOpen(chip('Metadata document'));
    await expect(rows().filter({ hasText: 'Demo agent' })).toHaveCount(1);
    for (const kind of await column(3).allTextContents()) {
        expect(kind).toBe('Metadata document');
    }
    for (const access of await column(5).allTextContents()) {
        expect(access).toMatch(/^Asked per person · \d+ allowed$/);
    }
});

test('the Retired chip lists only retired apps, which nobody may use', async () => {
    await chip('Retired').click();

    await expect(page).toHaveURL(`${IDP}/admin/apps?kind=retired`);
    await expectChipOpen(chip('Retired'));
    await expect(rows().filter({ hasText: INTRANET })).toHaveCount(1);
    for (const access of await column(5).allTextContents()) {
        expect(access).toBe('Nobody');
    }
    for (const signals of await column(6).allTextContents()) {
        expect(signals).toMatch(/^Retired/);
    }
});

test('Agents lists the apps known by their metadata document, with how many allowed each', async () => {
    const nav = page.getByRole('navigation', { name: 'Admin' });
    await nav.getByRole('link', { name: 'Agents' }).click();

    await expect(page).toHaveURL(`${IDP}/admin/agents`);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Agents' }),
    ).toBeVisible();
    await expect(nav.getByRole('link', { name: 'Agents' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expect(
        page.getByRole('navigation', { name: 'Filter apps' }),
    ).toHaveCount(0);
    const agents = page
        .getByRole('region', { name: 'Agents' })
        .locator('tbody tr');
    await expect(agents.filter({ hasText: 'Demo agent' })).toHaveCount(1);
    for (const access of await agents
        .locator('td:nth-child(5)')
        .allTextContents()) {
        expect(access).toMatch(/^Asked per person · \d+ allowed$/);
    }
});

test('a chip with no apps says so', async () => {
    // bin/sso-demo's apps are always there, so the list comes back empty
    // here (AppsListTest has the server's own empty list).
    await page.goto(`${IDP}/admin/apps`);
    await page.route(`${IDP}/admin/apps?kind=public`, async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        await route.fulfill({
            response,
            json: { ...body, props: { ...body.props, apps: [] } },
        });
    });

    await chip('Public, with PKCE').click();

    await expect(page).toHaveURL(`${IDP}/admin/apps?kind=public`);
    await expect(page.getByText('No apps of this kind.')).toBeVisible();
    await expect(table()).toHaveCount(0);
    await page.unrouteAll();
});

test('Add app leads to registering one, still under Apps', async () => {
    await page.goto(`${IDP}/admin/apps`);
    await page.getByRole('link', { name: 'Add app' }).click();

    await expect(page).toHaveURL(`${IDP}/admin/apps/new`);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Add app' }),
    ).toBeVisible();
    await expect(
        page
            .getByRole('navigation', { name: 'Admin' })
            .getByRole('link', { name: 'Apps', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
});
