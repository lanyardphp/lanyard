import { expect, test } from '@playwright/test';
import { ALICE, IDP, SECOND, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * The admin console's shell. Someone never made an admin gets a 403;
 * Two-Factor User, whom bin/sso-demo makes eligible to be an owner, is sent
 * to activate a role while none is active. Here the shell's break-glass
 * activates it (lanyard:break-glass), and the console shows the role with
 * its end, the break-glass banner and the nav, which opens as a sheet on a
 * phone.
 */
test('someone never made an admin gets a 403 from the console', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, SECOND);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    const response = await page.goto(`${IDP}/admin`);

    expect(response?.status()).toBe(403);
    await logOutOfIdp(page, 'Second User');
});

test('an owner with no role active is sent to activate one', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    await page.goto(`${IDP}/admin`);

    await expect(page).toHaveURL(`${IDP}/admin/activate`);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Activate an admin role' }),
    ).toBeVisible();
    const roles = page.getByRole('list', { name: 'Your admin roles' });
    await expect(roles.getByRole('listitem')).toHaveCount(1);
    await expect(roles.getByText('Owner', { exact: true })).toBeVisible();
    await expect(roles.getByText('Not active')).toBeVisible();
    await expect(
        page.getByRole('navigation', { name: 'Admin' }).getByRole('link'),
    ).toHaveCount(0);
    await logOutOfIdp(page, 'Two-Factor User');
});

test('a break-glass owner gets the console, with the role’s end and the banner', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Trying the console',
    );

    try {
        await page.goto(`${IDP}/admin`);

        await expect(page).toHaveURL(`${IDP}/admin`);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Overview' }),
        ).toBeVisible();
        await expect(page.getByText(/^Owner · until \d\d:\d\d$/)).toBeVisible();
        await expect(
            page.getByText(
                /^Break-glass owner access for Two-Factor User, until \d\d:\d\d$/,
            ),
        ).toBeVisible();
        const nav = page.getByRole('navigation', { name: 'Admin' });
        await expect(
            nav.getByRole('link', { name: 'Overview' }),
        ).toHaveAttribute('aria-current', 'page');

        await page.setViewportSize({ width: 375, height: 740 });
        await expect(nav).toBeHidden();
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBe(true);
        await page.getByRole('button', { name: 'Toggle sidebar' }).click();
        const sheet = page.getByRole('dialog');
        await expect(
            sheet.getByRole('link', { name: 'Overview' }),
        ).toHaveAttribute('aria-current', 'page');
        await sheet.getByRole('link', { name: 'Overview' }).click();
        await expect(sheet).toBeHidden();
        await expect(page).toHaveURL(`${IDP}/admin`);
    } finally {
        // Revoking ends the activation; then the eligibility bin/sso-demo
        // grants goes back, for the specs after.
        artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
        artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    }
    await logOutOfIdp(page, 'Two-Factor User');
});
