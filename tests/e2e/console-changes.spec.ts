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
 * Changing who is in a group and who may use an app, in the console, on a
 * group and an app made for this run (from the shell). Two-Factor User, a
 * break-glass owner (as in console-shell.spec.ts), adds Demo User to the
 * group until a day and removes them, then gives the app to the group and
 * to Second User and takes each away: Activity has each change, by them.
 * Second User, an access admin over the run's group alone, adds Demo User
 * to it, and may change neither Staff's members nor the app's access.
 */
test.describe.configure({ mode: 'serial' });

const RUN = randomUUID().slice(0, 8);
const GROUP = `qa-${RUN}`;
const QA = `QA ${RUN}`;
const WIKI = `Wiki ${RUN}`;
const ADMIN = 'Two-Factor User';

let page: Page;
let groupId: string;
let clientId: string;

/** A day the servers' clock reaches in this many days, as a date input writes it in the browser's zone. */
function inDays(days: number): string {
    const day = new Date(serverNow() + days * 86_400_000);

    return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

const activity = (on: Page) =>
    on.getByRole('group', { name: 'Activity, newest first' });

test.beforeAll(async ({ browser }) => {
    artisan('idp', 'lanyard:group', 'create', GROUP, `--display-name=${QA}`);
    artisan(
        'idp',
        'lanyard:client',
        WIKI,
        '--redirect-uri=https://wiki.example/callback',
        '--no-interaction',
    );
    [groupId, clientId] = artisan(
        'idp',
        'tinker',
        '--execute',
        `echo Lanyard\\Access\\Models\\Group::query()->where('name', '${GROUP}')->value('id'), ' ',` +
            ` Lanyard\\Models\\Client::query()->where('name', '${WIKI}')->value('id');`,
    )
        .trim()
        .split(' ');

    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Changing who has access',
    );
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, for the specs after.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    artisan('idp', 'lanyard:group', 'delete', GROUP);
    await logOutOfIdp(page, ADMIN);
    await page.close();
});

test('an owner adds a member until a day and removes them, each in Activity', async () => {
    await page.goto(`${IDP}/admin/groups/${groupId}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(QA);
    const add = page.getByRole('form', { name: `Add someone to ${QA}` });
    await add.getByLabel('Email').fill('demo@keyring.test');
    await add.getByLabel('Until (optional)').fill(inDays(10));
    await add.getByRole('button', { name: `Add to ${QA}` }).click();

    await expect(page.getByText(`Demo User is in ${QA}.`)).toBeVisible();
    const demo = page
        .getByRole('region', { name: 'Members' })
        .getByRole('row')
        .filter({ hasText: 'Demo User' });
    await expect(demo).toContainText('until ');

    await demo.getByRole('button', { name: 'Remove… Demo User' }).click();
    const dialog = page.getByRole('dialog', {
        name: `Remove Demo User from ${QA}?`,
    });
    await dialog.getByRole('button', { name: `Remove from ${QA}` }).click();

    await expect(
        page.getByText(`Demo User is no longer in ${QA}.`),
    ).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText(`Nobody is in ${QA}.`)).toBeVisible();

    await page.goto(`${IDP}/admin/activity?kind=access`);
    for (const change of ['added', 'removed']) {
        await expect(activity(page)).toContainText(
            `Member ${change} · Demo User · ${QA} · by ${ADMIN}`,
        );
    }
});

test('an owner gives the app to the group and to a person and takes each away, each in Activity', async () => {
    await page.goto(`${IDP}/admin/apps/${clientId}`);
    await page.getByRole('link', { name: 'Give access' }).click();
    const who = page.getByRole('region', { name: 'Who has access' });
    await expect(who).toContainText('nobody has been given access yet');

    const group = page.getByRole('form', { name: 'Give a group access' });
    await group.getByLabel('Group').selectOption({ label: QA });
    await group.getByRole('button', { name: 'Give access' }).click();
    await expect(page.getByText(`${QA} may use ${WIKI}.`)).toBeVisible();

    const person = page.getByRole('form', { name: 'Give a person access' });
    await person.getByLabel('Email').fill(SECOND.email);
    await person.getByLabel('Until (optional)').fill(inDays(10));
    await person.getByRole('button', { name: 'Give access' }).click();
    await expect(page.getByText(`Second User may use ${WIKI}.`)).toBeVisible();

    await expect(
        who.getByRole('listitem').filter({ hasText: QA }),
    ).toContainText('group');
    const second = who.getByRole('listitem').filter({ hasText: 'Second User' });
    await expect(second).toContainText('on their own');
    await expect(second).toContainText('until ');

    for (const name of [QA, 'Second User']) {
        await who.getByRole('button', { name: `Remove… ${name}` }).click();
        const dialog = page.getByRole('dialog', {
            name: `Take away ${name}’s access to ${WIKI}?`,
        });
        await dialog.getByRole('button', { name: 'Take away access' }).click();
        await expect(
            page.getByText(`${name} may no longer use ${WIKI}.`),
        ).toBeVisible();
        await expect(dialog).toHaveCount(0);
    }
    await expect(who).toContainText('nobody has been given access yet');

    await page.goto(`${IDP}/admin/activity?kind=access`);
    for (const change of ['Assigned', 'Unassigned']) {
        await expect(activity(page)).toContainText(
            `${change} · ${WIKI} · ${QA} · by ${ADMIN}`,
        );
        await expect(activity(page)).toContainText(
            `${change} · Second User · ${WIKI} · by ${ADMIN}`,
        );
    }
});

test('an access admin over the group changes its members, and neither Staff’s nor the app’s access', async ({
    browser,
}) => {
    artisan(
        'idp',
        'lanyard:admin',
        'grant',
        SECOND.email,
        'access-admin',
        `--group=${GROUP}`,
    );
    artisan(
        'idp',
        'tinker',
        '--execute',
        `app(Lanyard\\Admin\\AdminRoles::class)->activate((string) App\\Models\\User::query()->where('email', '${SECOND.email}')->value('id'), Lanyard\\Admin\\Role::AccessAdmin, Lanyard\\Admin\\RoleScope::group(${groupId}), 15, 'Looking after ${QA}');`,
    );
    const second = await browser.newPage();

    try {
        await second.goto(`${IDP}/login`);
        await signInOnIdp(second, SECOND);
        await expect(second).toHaveURL(`${IDP}/dashboard`);
        await second.goto(`${IDP}/admin/groups/${groupId}`);
        const add = second.getByRole('form', { name: `Add someone to ${QA}` });
        await add.getByLabel('Email').fill('demo@keyring.test');
        await add.getByRole('button', { name: `Add to ${QA}` }).click();
        await expect(second.getByText(`Demo User is in ${QA}.`)).toBeVisible();
        await expect(
            second.getByRole('button', { name: 'Remove… Demo User' }),
        ).toBeVisible();

        await second.goto(`${IDP}/admin/groups`);
        await second
            .getByRole('region', { name: 'Groups', exact: true })
            .getByRole('link', { name: 'Staff', exact: true })
            .click();
        await expect(second.getByRole('heading', { level: 1 })).toHaveText(
            'Staff',
        );
        await expect(
            second.getByRole('form', { name: 'Add someone to Staff' }),
        ).toHaveCount(0);
        await expect(
            second.getByRole('button', { name: /^Remove/ }),
        ).toHaveCount(0);

        await second.goto(`${IDP}/admin/apps/${clientId}?tab=access`);
        await expect(
            second.getByRole('heading', { level: 1, name: WIKI }),
        ).toBeVisible();
        await expect(
            second.getByRole('region', { name: 'Give access' }),
        ).toHaveCount(0);
        await expect(
            second.getByRole('link', { name: 'Give access' }),
        ).toHaveCount(0);
    } finally {
        artisan(
            'idp',
            'lanyard:admin',
            'revoke',
            SECOND.email,
            'access-admin',
            `--group=${GROUP}`,
        );
        await logOutOfIdp(second, 'Second User');
        await second.close();
    }

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(activity(page)).toContainText(
        `Member added · Demo User · ${QA} · by Second User`,
    );
});
