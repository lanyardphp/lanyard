import { expect, test } from '@playwright/test';
import { emailedLink, mailSentSoFar } from './helpers';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    SECOND,
    answerChallenge,
    artisan,
    configureSp,
    expectSignedOut,
    serverNow,
    signInOnApp,
    signInOnIdp,
    travel,
} from './sso';

/**
 * The demo script from README.md, end to end, against the three Valet hosts.
 * Run it on fresh databases: bin/sso-demo, then
 * npx playwright test -c playwright.sso.config.ts sso-demo
 */

// The danger zone wants a verification from the last 5 minutes. App B runs
// with a shorter window while this runs, so the servers' clocks only jump a
// few seconds past it.
const MAX_AGE = 15;

test.beforeAll(() =>
    configureSp('b', { OIDC_DANGER_ZONE_MAX_AGE: String(MAX_AGE) }),
);
test.afterAll(() => configureSp('b'));

test('the SSO demo script', async ({ browser, page }) => {
    test.setTimeout(300_000);

    await test.step('1. sign in on app A, then open app B: in without a form', async () => {
        await signInOnApp(page, APP_A, ALICE);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

        const visited: string[] = [];
        page.on('framenavigated', (frame) => visited.push(frame.url()));

        await page.goto(APP_B);
        await expect(page).toHaveURL(`${APP_B}/`);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
        await expect(page.getByTestId('acr')).toHaveText('aal2');
        expect(
            visited.filter(
                (url) =>
                    url.startsWith(`${IDP}/login`) ||
                    url.startsWith(`${IDP}/confirm`),
            ),
        ).toEqual([]);
    });

    await test.step('2. B’s danger zone: the IdP verifies again, B gets a fresh auth_time', async () => {
        const before = Number(
            await page.getByTestId('auth-time').getAttribute('data-value'),
        );
        travel(MAX_AGE + 2);

        await page.getByRole('link', { name: 'Danger zone' }).click();
        await expect(page).toHaveURL(new RegExp(`^${IDP}/confirm`));
        await answerChallenge(page, ALICE);

        await expect(page).toHaveURL(`${APP_B}/danger-zone`);
        const after = Number(
            await page.getByTestId('auth-time').getAttribute('data-value'),
        );
        expect(after).toBeGreaterThan(before);
        expect(serverNow() / 1000 - after).toBeLessThan(MAX_AGE);
    });

    await test.step('3. end the session in the IdP’s session list: A and B are signed out', async () => {
        const otherDevice = await browser.newContext({
            ignoreHTTPSErrors: true,
        });
        const admin = await otherDevice.newPage();
        await admin.goto(`${IDP}/login`);
        await signInOnIdp(admin, ALICE);
        await expect(admin).toHaveURL(`${IDP}/dashboard`);
        await expect(
            admin.getByRole('heading', { name: 'Connected apps' }),
        ).toBeVisible();

        await admin.goto(`${IDP}/settings/security`);
        const end = admin.getByRole('button', { name: 'End session' });
        await expect(end).toHaveCount(1);
        await end.click();
        await expect(end).toHaveCount(0);
        await otherDevice.close();

        await expectSignedOut(page, APP_A);
        await expectSignedOut(page, APP_B);
    });

    await test.step('4. invite by email in A, accept from the mail, listed by name', async () => {
        await signInOnApp(page, APP_A, ALICE);

        await page.getByRole('link', { name: 'Teams' }).click();
        await page.getByLabel('Name').fill('Platform');
        await page.getByRole('button', { name: 'Create team' }).click();
        const team = page.url();

        const mark = mailSentSoFar();
        await page.getByLabel('Email address').fill(SECOND.email);
        await page.getByRole('button', { name: 'Send invitation' }).click();
        await expect(page.getByRole('status')).toHaveText(
            `Invitation sent to ${SECOND.email}.`,
        );

        const link = await emailedLink(
            new RegExp(`${APP_A.replace(/[.]/g, '\\.')}/invites/[A-Za-z0-9]+`),
            mark,
        );

        const invitee = await browser.newContext({ ignoreHTTPSErrors: true });
        const second = await invitee.newPage();
        await second.goto(link);
        await signInOnIdp(second, SECOND);
        await second.getByRole('button', { name: 'Join Platform' }).click();
        await expect(second.getByTestId('members')).toContainText(
            'Second User (you)',
        );
        await invitee.close();

        await page.goto(team);
        await expect(page.getByTestId('members')).toContainText('Second User');
        await expect(page.getByTestId('members')).toContainText(
            'Two-Factor User',
        );
    });

    await test.step('5. A’s and B’s users tables: only subs, different in each app', async () => {
        const users = (where: 'a' | 'b') =>
            JSON.parse(
                artisan(
                    where,
                    'tinker',
                    '--execute',
                    'echo json_encode(["columns" => Schema::getColumnListing("users"), "subs" => DB::table("users")->orderBy("id")->pluck("sub")]);',
                ),
            ) as { columns: string[]; subs: string[] };

        const a = users('a');
        const b = users('b');

        expect(a.columns).toEqual(['id', 'sub', 'created_at', 'updated_at']);
        expect(b.columns).toEqual(['id', 'sub', 'created_at', 'updated_at']);
        expect(a.subs).toHaveLength(2); // the inviter and the invitee
        expect(b.subs).toHaveLength(1); // the inviter
        expect(a.subs).not.toContain(b.subs[0]);
    });
});
