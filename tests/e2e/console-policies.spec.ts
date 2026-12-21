import { randomUUID } from 'node:crypto';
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
    travel,
} from './sso';

/**
 * Minimum levels, sessions and lockouts in the console. Two-Factor User, a
 * break-glass owner (as in console-shell.spec.ts), raises the minimum level
 * of a group made for this run, with Second User in it, to aal2 and applies
 * it now: Second User, signed in at app A with an authenticator app, is
 * signed out of it, and once their IdP session has gone on at aal1 (as in
 * sso-minimum.spec.ts) app A's silent sign-in can't sign them back in. Then they end Second User's
 * session at the IdP, and once Second User is back, sign them out
 * everywhere. Last, Second User is locked out (as Keyring marks a password
 * refused at its cap) and the owner unlocks them, after which they sign in.
 * Activity has each, by the owner.
 */
test.describe.configure({ mode: 'serial' });

const RUN = randomUUID().slice(0, 8);
const GROUP = `qa-${RUN}`;
const QA = `QA ${RUN}`;
const ADMIN = 'Two-Factor User';

let page: Page;
let second: Page;
let groupId: string;
let secondId: string;

/**
 * Past Keyring's keyring.sessions.levels.aal2.idle (1 hour), within the
 * session's own idle (2 hours): the IdP session goes on at aal1.
 */
const PAST_AAL2_IDLE = 61 * 60;

const activity = (on: Page) =>
    on.getByRole('group', { name: 'Activity, newest first' });

/** Keyring's lock at the cap on failures in a row, from every browser. */
function lockSecondUser(): void {
    artisan(
        'idp',
        'tinker',
        '--execute',
        `Keyring\\Models\\FailureCount::query()->updateOrCreate(` +
            `['authenticatable_type' => (new App\\Models\\User)->getMorphClass(), 'authenticatable_id' => ${secondId}, 'authenticator' => 'password'],` +
            ` ['factor' => 'password', 'failures' => 80, 'known_failures' => 20, 'locked_at' => now(), 'known_locked_at' => now()]);`,
    );
}

async function signInAsSecond(): Promise<void> {
    await second.goto(`${IDP}/login`);
    await signInOnIdp(second, SECOND);
    await expect(second).toHaveURL(`${IDP}/dashboard`);
}

async function expectSecondSignedOutOfIdp(): Promise<void> {
    await second.goto(`${IDP}/dashboard`);
    await expect(second).toHaveURL(new RegExp(`^${IDP}/login`));
}

test.beforeAll(async ({ browser }) => {
    artisan('idp', 'lanyard:group', 'create', GROUP, `--display-name=${QA}`);
    artisan('idp', 'lanyard:member', 'add', GROUP, SECOND.email);
    // Whatever IdP sessions earlier specs left them, so their page lists this spec's alone.
    artisan('idp', 'keyring:sign-out', SECOND.email);
    [groupId, secondId] = artisan(
        'idp',
        'tinker',
        '--execute',
        `echo Lanyard\\Access\\Models\\Group::query()->where('name', '${GROUP}')->value('id'), ' ',` +
            ` App\\Models\\User::query()->where('email', '${SECOND.email}')->value('id');`,
    )
        .trim()
        .split(' ');

    page = await browser.newPage();
    second = await browser.newPage();
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, for the specs after. Second User leaves no lock or
    // group behind, whatever failed.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    artisan('idp', 'lanyard:group', 'delete', GROUP);
    artisan(
        'idp',
        'tinker',
        '--execute',
        `app(Keyring\\KeyringManager::class)->unlock(App\\Models\\User::query()->findOrFail(${secondId}));`,
    );
    artisan('idp', 'keyring:sign-out', SECOND.email);
    await logOutOfIdp(page, ADMIN);
    await page.close();
    await second.close();
});

test('an owner raises a group’s minimum level and applies it now, which signs its member out of app A', async () => {
    await signInOnApp(second, APP_A, SECOND);
    await expect(second.getByTestId('name')).toHaveText('Second User');
    travel(PAST_AAL2_IDLE);
    // The owner signs in after the clocks move, so the hour break-glass gives them is still to come.
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Holding people to a level',
    );

    await page.goto(`${IDP}/admin/groups/${groupId}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(QA);
    const minimum = page.getByRole('form', {
        name: `Minimum level for ${QA}`,
    });
    await minimum.getByLabel('Minimum level').selectOption('aal2');
    await minimum.getByLabel('Apply now').check();
    await minimum.getByRole('button', { name: 'Save' }).click();

    await expect(
        page.getByText(
            /^Saved, and its members are signed out of \d+ apps?\.$/,
        ),
    ).toBeVisible();
    await expect(
        page.getByText('Its members sign in to every app at aal2 or above.'),
    ).toBeVisible();
    await expectSignedOut(second, APP_A);

    await page.getByRole('link', { name: 'Minimum levels' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        'Minimum levels',
    );
    await expect(page.getByRole('region', { name: 'Provider' })).toContainText(
        'LANYARD_MINIMUM_ACR',
    );
    await expect(
        page
            .getByRole('region', { name: 'Groups’ minimum levels' })
            .getByRole('row')
            .filter({ hasText: QA }),
    ).toContainText('aal2');

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(activity(page)).toContainText(
        `Group minimum set · ${QA} · aal2 · by ${ADMIN}`,
    );
});

test('an owner ends Second User’s session, then signs them out everywhere, each in Activity', async () => {
    const sessions = page.getByRole('region', {
        name: 'Where they’re signed in',
    });

    await page.goto(`${IDP}/admin/people/${secondId}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        'Second User',
    );
    await expect(sessions.getByRole('row')).toHaveCount(2);
    await sessions.getByRole('button', { name: /^End session/ }).click();
    await expect(
        page.getByText('Second User is signed out of that browser.'),
    ).toBeVisible();
    await expect(page.getByText('Signed in nowhere right now.')).toBeVisible();
    await expectSecondSignedOutOfIdp();

    await signInAsSecond();
    await page.reload();
    await page.getByRole('button', { name: 'Sign out everywhere…' }).click();
    const dialog = page.getByRole('dialog', {
        name: 'Sign Second User out everywhere?',
    });
    await dialog.getByRole('button', { name: 'Sign out everywhere' }).click();
    await expect(
        page.getByText('Second User is signed out everywhere.'),
    ).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Signed in nowhere right now.')).toBeVisible();
    await expectSecondSignedOutOfIdp();

    await page.goto(`${IDP}/admin/activity?kind=logout`);
    for (const which of ['one browser', 'everywhere']) {
        await expect(activity(page)).toContainText(
            `Sessions ended · Second User · ${which} · by ${ADMIN}`,
        );
    }
});

test('an owner unlocks Second User, who then signs in, in Activity', async () => {
    lockSecondUser();
    await second.goto(`${IDP}/login`);
    await second.getByLabel('Work email').fill(SECOND.email);
    await second.getByRole('button', { name: 'Continue' }).click();
    await second.getByLabel('Password', { exact: true }).fill(SECOND.password);
    await second.getByRole('button', { name: 'Sign in', exact: true }).click();
    // Refused with the right password, as for a wrong one: the page doesn't say an account is locked.
    await expect(
        second.getByText('These credentials do not match our records.'),
    ).toBeVisible();

    await page.goto(`${IDP}/admin`);
    await page.getByRole('link', { name: 'Lockouts' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        'Lockouts',
    );
    const row = page
        .getByRole('region', { name: 'Locked out' })
        .getByRole('row')
        .filter({ hasText: 'Second User' });
    await expect(row).toContainText('Password from every browser since');
    await row.getByRole('button', { name: 'Unlock… Second User' }).click();
    const dialog = page.getByRole('dialog', { name: 'Unlock Second User?' });
    await dialog.getByRole('button', { name: 'Unlock Second User' }).click();
    await expect(
        page.getByText('Second User can sign in again.'),
    ).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await expect(row).toHaveCount(0);

    await signInAsSecond();
    await logOutOfIdp(second, 'Second User');

    await page.goto(`${IDP}/admin/activity?kind=access`);
    await expect(activity(page)).toContainText(
        `Account unlocked · Second User · password · by ${ADMIN}`,
    );
});
