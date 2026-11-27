import { expect, type Locator, type Page, test } from '@playwright/test';
import { createUser, signInWithTwoFactors, type TestUser } from './helpers';

/**
 * Sign in and reach Settings the way a person does: one full page load (the
 * login page), then only in-app links. The browser keeps the login page's
 * referrer policy for all of them, so these cover Keyring's choice of policy:
 * the app still gets a Referer, and a failed form comes back to its own page
 * instead of landing on the dashboard by way of /login.
 */
async function signInAndOpenSettings(page: Page, user: TestUser) {
    await signInWithTwoFactors(page, user);

    await page.getByRole('button', { name: user.name }).click();
    await page.getByRole('menuitem', { name: 'Settings' }).click();
    await expect(page).toHaveURL(/\/settings\/profile/);
}

test('a refused name stays on the profile page', async ({ page }) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    await page.getByLabel('Name').fill('x'.repeat(300));
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByText(/must not be greater than 255/)).toBeVisible();
    await expect(page).toHaveURL(/\/settings\/profile/);
});

test('a wrong current password stays on the security page', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    await page.getByRole('link', { name: 'Security' }).click();
    await expect(page).toHaveURL(/\/settings\/security/);

    // The form opens from the password's row among the sign-in methods.
    await page.getByRole('button', { name: 'Change', exact: true }).click();
    await page.getByLabel('Current password').fill('not the password');
    await page
        .getByLabel('New password', { exact: true })
        .fill('a new passphrase long enough');
    await page
        .getByLabel('Confirm new password')
        .fill('a new passphrase long enough');
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByText(/password is incorrect/i)).toBeVisible();
    await expect(page).toHaveURL(/\/settings\/security/);
});

/** Keyboard focus shows as a 2 px outline in Signal Blue, the theme's ring. */
async function expectFocusOutline(element: Locator) {
    await expect(element).toBeFocused();
    await expect(element).toHaveCSS('outline-style', 'solid');
    await expect(element).toHaveCSS('outline-width', '2px');
    await expect(element).toHaveCSS('outline-color', 'rgb(43, 123, 255)');
}

test('keyboard focus shows on the settings tabs and the profile form', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    const tabs = page.getByRole('navigation', { name: 'Settings' });
    await tabs.getByRole('link', { name: 'Profile' }).focus();

    for (const name of ['Security', 'Appearance']) {
        await page.keyboard.press('Tab');
        await expectFocusOutline(tabs.getByRole('link', { name }));
    }

    await page.keyboard.press('Tab');
    await expectFocusOutline(page.getByLabel('Name'));

    await page.keyboard.press('Tab');
    await expectFocusOutline(
        page.getByRole('button', { name: 'Save' }).first(),
    );
});

test('the settings tabs say which page is open', async ({ page }) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    const tabs = page.getByRole('navigation', { name: 'Settings' });
    const profile = tabs.getByRole('link', { name: 'Profile' });
    const security = tabs.getByRole('link', { name: 'Security' });

    await expect(profile).toHaveAttribute('aria-current', 'page');
    await expect(security).not.toHaveAttribute('aria-current');

    await security.click();
    await expect(page).toHaveURL(/\/settings\/security/);
    await expect(security).toHaveAttribute('aria-current', 'page');
    await expect(profile).not.toHaveAttribute('aria-current');
});

test('the theme switch says which theme is on and works from the keyboard', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);
    await page.getByRole('link', { name: 'Appearance' }).click();
    await expect(page).toHaveURL(/\/settings\/appearance/);

    const theme = page.getByRole('group', { name: 'Theme' });
    const dark = theme.getByRole('button', { name: 'Dark' });
    const system = theme.getByRole('button', { name: 'Follow system' });

    await expect(system).toHaveAttribute('aria-pressed', 'true');
    await expect(dark).toHaveAttribute('aria-pressed', 'false');

    await theme.getByRole('button', { name: 'Light' }).focus();
    await page.keyboard.press('Tab');
    await expectFocusOutline(dark);
    await page.keyboard.press('Space');

    await expect(dark).toHaveAttribute('aria-pressed', 'true');
    await expect(system).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('html')).toHaveClass(/\bdark\b/);

    // The choice is kept for the next page load.
    await page.reload();
    await expect(dark).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('html')).toHaveClass(/\bdark\b/);
});

test('with reduced motion the settings pages finish every transition at once', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    await expect(page.getByRole('button', { name: 'Save' }).first()).toHaveCSS(
        'transition-duration',
        '1e-05s',
    );
});
