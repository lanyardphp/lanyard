import { expect, test } from '@playwright/test';
import { expectBothThemes } from './helpers';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    SECOND,
    artisan,
    expectSignedOut,
    signInOnApp,
    signInOnIdp,
    travel,
} from './sso';

/**
 * Second User may use app A and not app B: bin/sso-demo gives app B to the
 * Engineering group, which DatabaseSeeder leaves them out of.
 */
test('someone without access to app B gets the IdP’s page, whose way back gives app B access_denied', async ({
    page,
}) => {
    await page.goto(APP_B);
    await page.getByRole('link', { name: 'Sign in' }).click();

    // The authorize request's full page load, not the login form's Inertia
    // visit to it (answered 409) or the first one, sent to the form (302).
    const noAccess = page.waitForResponse(
        (response) =>
            response.url().startsWith(`${IDP}/oauth/authorize?`) &&
            response.request().resourceType() === 'document' &&
            !(response.headers().location ?? '').startsWith(`${IDP}/login`),
    );
    await signInOnIdp(page, SECOND);

    expect((await noAccess).status()).toBe(403);
    await expect(
        page.getByRole('heading', { name: 'You can’t use App B' }),
    ).toBeVisible();

    await page.getByRole('link', { name: 'Back to App B' }).click();

    await expect(page).toHaveURL(`${APP_B}/`);
    await expect(page.getByRole('alert')).toHaveText(
        'The identity provider said: access_denied',
    );
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
});

/**
 * The no-access page in both themes (expectBothThemes), with its form:
 * app B takes requests (bin/sso-demo). Nothing is asked for.
 */
test('the no-access page follows the system’s theme or the appearance cookie, without a script', async ({
    page,
}) => {
    await page.goto(APP_B);
    await page.getByRole('link', { name: 'Sign in' }).click();
    await signInOnIdp(page, SECOND);
    await expect(
        page.getByRole('heading', { name: 'You can’t use App B' }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Ask for access' }),
    ).toBeVisible();

    await expectBothThemes(page);
});

/** App B as bin/sso-demo registers it. */
const APP_B_ID = '019a9a00-0000-7000-8000-00000000000b';

/**
 * App B takes requests (bin/sso-demo). Taken out of Engineering, Two-Factor
 * User asks on the IdP's page, which then says the request is pending; an
 * operator approves it with `lanyard:access-requests approve`, and the next
 * sign-in at app B works; signing out there ends the IdP session. Two-Factor
 * User, as app B knows them already, so app B's people and their IdP
 * sessions stay as sso-demo.spec.ts counts them. The membership goes back,
 * and the assignment the approval made goes, for the specs after.
 */
test('someone without access to app B asks on the IdP’s page, and once an operator approves, signs in at app B', async ({
    page,
}) => {
    const reason = 'Covering for the B team this week';
    let approved = false;
    artisan('idp', 'lanyard:member', 'remove', 'engineering', ALICE.email);

    try {
        await page.goto(APP_B);
        await page.getByRole('link', { name: 'Sign in' }).click();
        await signInOnIdp(page, ALICE);
        await expect(
            page.getByRole('heading', { name: 'You can’t use App B' }),
        ).toBeVisible();

        await page.getByLabel('Why you need it').fill(reason);
        await page.getByRole('button', { name: 'Ask for access' }).click();

        await expect(page.getByText('Request pending')).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Back to App B' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Ask for access' }),
        ).toHaveCount(0);

        // lanyard:access-requests list: | ID | User ID | App | Asked at | Reason |
        const id = artisan('idp', 'lanyard:access-requests', 'list')
            .split('\n')
            .find((line) => line.includes(reason))
            ?.split('|')[1]
            ?.trim();
        expect(id).toMatch(/^\d+$/);
        artisan(
            'idp',
            'lanyard:access-requests',
            'approve',
            id as string,
            `--by=${SECOND.email}`,
        );
        approved = true;

        await page.goto(APP_B);
        await page.getByRole('link', { name: 'Sign in' }).click();
        await expect(page).toHaveURL(`${APP_B}/`);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

        await page.getByRole('button', { name: 'Sign out' }).click();
        await expect(page).toHaveURL(`${APP_B}/`);
        await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
    } finally {
        artisan('idp', 'lanyard:member', 'add', 'engineering', ALICE.email);

        if (approved) {
            artisan(
                'idp',
                'lanyard:assign',
                'remove',
                APP_B_ID,
                `--person=${ALICE.email}`,
            );
        }
    }
});

/**
 * Two-Factor User may use app A (Staff) and app B (Engineering). Taken out
 * of Engineering by an operator, they're signed out of app B through its
 * back-channel, and app A and the IdP keep their sessions, which signing
 * out of app A then ends. The membership goes back afterwards, for the
 * specs that sign them in to app B.
 */
test('losing access to app B signs the person out of app B on its next request, and app A stays signed in', async ({
    page,
}) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    artisan('idp', 'lanyard:member', 'remove', 'engineering', ALICE.email);

    try {
        await expectSignedOut(page, APP_B);

        await page.goto(APP_A);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
        await page.goto(`${IDP}/dashboard`);
        await expect(page).toHaveURL(`${IDP}/dashboard`);

        await page.goto(APP_A);
        await page.getByRole('button', { name: 'Sign out' }).click();
        await expect(page).toHaveURL(`${APP_A}/`);
        await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
    } finally {
        artisan('idp', 'lanyard:member', 'add', 'engineering', ALICE.email);
    }
});

/**
 * Two-Factor User's Engineering membership gets an expiry. The servers'
 * clocks move past it, and `lanyard:sweep` (every minute in production)
 * signs them out of app B; app A, which Staff gives them, keeps its session,
 * and signing out there ends the IdP's. The membership goes back without an
 * expiry afterwards, for the specs that sign them in to app B.
 */
test('an expired membership signs the person out of app B at the next sweep, and app A stays signed in', async ({
    page,
}) => {
    artisan(
        'idp',
        'lanyard:member',
        'add',
        'engineering',
        ALICE.email,
        '--expires=+10 minutes',
    );

    try {
        await signInOnApp(page, APP_A, ALICE);
        await page.goto(APP_B);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

        travel(10 * 60);
        artisan('idp', 'lanyard:sweep');

        await expectSignedOut(page, APP_B);

        await page.goto(APP_A);
        await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
        await page.getByRole('button', { name: 'Sign out' }).click();
        await expect(page).toHaveURL(`${APP_A}/`);
        await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
    } finally {
        artisan('idp', 'lanyard:member', 'add', 'engineering', ALICE.email);
    }
});
