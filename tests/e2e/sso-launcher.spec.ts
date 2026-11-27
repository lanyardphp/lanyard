import { expect, test } from '@playwright/test';
import { expectSignInParts } from './helpers';
import { ALICE, APP_A, IDP, SECOND, artisan, signInOnIdp } from './sso';

/** App B, as bin/sso-demo registers it. */
const APP_B_ID = '019a9a00-0000-7000-8000-00000000000b';

/**
 * The IdP's dashboard lists Second User's apps (Lanyard's launcher): app A,
 * which Staff may use, opens at app A's initiate-login route (bin/sso-demo
 * registers it) with the IdP as iss, and app A signs them in from the IdP's
 * session without asking again. Its link shows when the keyboard is on it,
 * and afterwards its letter says they signed in there.
 */
test('from the IdP’s dashboard, someone follows app A’s link and is signed in at app A', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, SECOND);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    const yourApps = page.getByRole('region', { name: 'Your apps' });
    const appA = yourApps.getByRole('link', { name: 'App A' });
    await expect(appA).toHaveAttribute(
        'href',
        `${APP_A}/auth/initiate-login?iss=${encodeURIComponent(IDP)}`,
    );

    await appA.focus();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    await expect(appA).toBeFocused();
    await expect(appA).toHaveCSS('outline-style', 'solid');
    await expect(appA).toHaveCSS('outline-width', '2px');

    await appA.click();

    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByTestId('name')).toHaveText('Second User');

    await page.goto(`${IDP}/dashboard`);
    await expect(appA).toHaveAccessibleName(/^App A, (last )?signed in /);
});

/**
 * App B takes requests (bin/sso-demo) and Second User isn't in Engineering:
 * the dashboard offers it, and asking comes back to the dashboard, which
 * then says the request is pending. The request is denied afterwards, for
 * the specs after.
 */
test('from the IdP’s dashboard, someone asks for app B and sees the request pending', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, SECOND);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    const yourApps = page.getByRole('region', { name: 'Your apps' });
    const askForAccess = page.getByRole('region', { name: 'Ask for access' });
    await expect(yourApps.getByRole('link', { name: 'App B' })).toHaveCount(0);

    try {
        await askForAccess
            .getByRole('button', { name: 'Ask for access to App B' })
            .click();

        await expect(askForAccess.getByText('Request pending')).toBeVisible();
        await expect(page).toHaveURL(`${IDP}/dashboard`);
        await expect(
            askForAccess.getByRole('button', {
                name: 'Ask for access to App B',
            }),
        ).toHaveCount(0);
    } finally {
        // lanyard:access-requests list: | ID | User ID | App | Asked at | Reason |
        for (const line of artisan('idp', 'lanyard:access-requests', 'list')
            .split('\n')
            .filter((row) => row.includes('App B'))) {
            artisan(
                'idp',
                'lanyard:access-requests',
                'deny',
                line.split('|')[1].trim(),
                `--by=${ALICE.email}`,
            );
        }
    }
});

/**
 * App B stops taking requests while Second User's dashboard still offers
 * it: asking comes back to the dashboard with a sentence for them, not the
 * API's refusal (worded for operators, naming its field), and App B is no
 * longer offered. App B takes requests again afterwards, for the specs after.
 */
test('asking for an app that stopped taking requests says so in plain words, and the list no longer offers it', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, SECOND);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    const askForAccess = page.getByRole('region', { name: 'Ask for access' });
    const askForAppB = askForAccess.getByRole('button', {
        name: 'Ask for access to App B',
    });
    await expect(askForAppB).toBeVisible();

    try {
        artisan(
            'idp',
            'lanyard:client-settings',
            APP_B_ID,
            '--not-requestable',
        );
        await askForAppB.click();

        await expect(page).toHaveURL(`${IDP}/dashboard`);
        await expect(
            askForAccess.getByText(
                'You can’t ask for that app now. The list above shows what you can open and ask for.',
            ),
        ).toBeVisible();
        await expect(page.getByText('(client_id)')).toHaveCount(0);
        await expect(askForAppB).toHaveCount(0);
    } finally {
        artisan('idp', 'lanyard:client-settings', APP_B_ID, '--requestable');
    }
});

/**
 * The launcher is a page people touch: one heading, and App B's button (it
 * takes requests again, and Second User's last one was declined) at least
 * 44 px each way.
 */
test('the launcher has one heading and its buttons are 44 px targets', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, SECOND);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    await expect(
        page.getByRole('button', { name: 'Ask for access to App B' }),
    ).toBeVisible();
    await expectSignInParts(page);
});
