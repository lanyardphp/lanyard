import { expect, test } from '@playwright/test';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    expectSignedOut,
    signInOnApp,
    signInOnIdp,
} from './sso';

test('ending the session in the IdP’s session list signs out app A and app B', async ({
    browser,
    page,
}) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    // The same person on another device, in Settings → Security.
    const other = await browser.newContext({ ignoreHTTPSErrors: true });
    const admin = await other.newPage();
    await admin.goto(`${IDP}/login`);
    await signInOnIdp(admin, ALICE);
    await expect(admin).toHaveURL(`${IDP}/dashboard`);
    await admin.goto(`${IDP}/settings/security`);
    // Every session but this one: the first browser's (and any left over).
    const end = admin.getByRole('button', { name: 'End session' });
    await expect(end.first()).toBeVisible();
    while ((await end.count()) > 0) {
        const count = await end.count();
        await end.first().click();
        await expect(end).toHaveCount(count - 1);
    }
    await other.close();

    await expectSignedOut(page, APP_A);
    await expectSignedOut(page, APP_B);
});

test('signing out of app A signs out app B and the IdP', async ({ page }) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    await page.goto(APP_A);
    await page.getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();

    await expectSignedOut(page, APP_B);
    await page.goto(`${IDP}/dashboard`);
    await expect(page).toHaveURL(`${IDP}/login`);
});
