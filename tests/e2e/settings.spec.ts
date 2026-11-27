import { expect, type Locator, type Page, test } from '@playwright/test';
import {
    createUser,
    requirePasswordChange,
    signInWithPassword,
    signInWithTwoFactors,
    type TestUser,
} from './helpers';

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

    await page
        .getByRole('navigation', { name: 'Settings' })
        .getByRole('link', { name: 'Security' })
        .click();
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

const INK = 'rgb(17, 19, 24)';

test('a refused field says so in ink words beside a glyph, tied to the field', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);

    const name = page.getByLabel('Name');
    await name.fill('x'.repeat(300));
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toHaveAccessibleDescription(
        /must not be greater than 255/,
    );

    const error = page.locator(
        `[id="${await name.getAttribute('aria-describedby')}"]`,
    );
    await expect(error).toHaveText(/must not be greater than 255/);
    await expect(error.locator('svg')).toBeVisible();
    await expect(error).toHaveCSS('color', INK);
});

/** No shield or padlock glyphs, red or not. */
async function expectNoShieldsOrPadlocks(page: Page) {
    await expect(
        page.locator('svg[class*="lucide-shield"], svg[class*="lucide-lock"]'),
    ).toHaveCount(0);
}

test('the security page names the session’s assurance in a neutral tag', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInAndOpenSettings(page, user);
    await page
        .getByRole('navigation', { name: 'Settings' })
        .getByRole('link', { name: 'Security' })
        .click();
    await expect(page).toHaveURL(/\/settings\/security/);

    // Two factors is an "on" tag: link-blue words on the wash, no border.
    const tag = page.getByText('Two factors (AAL2)', { exact: true });
    await expect(tag).toHaveCSS('color', 'rgb(30, 102, 216)');
    await expect(tag).toHaveCSS('border-top-color', 'rgba(0, 0, 0, 0)');
    await expectNoShieldsOrPadlocks(page);
});

test('one factor gets a plain tag and the notices are ink, not amber or red', async ({
    page,
}) => {
    const user = createUser();
    requirePasswordChange(user);
    await signInWithPassword(page, user.email, user.password);
    await expect(page).toHaveURL(/\/settings\/security/);

    // A plain tag: muted words inside a line border.
    const tag = page.getByText('One factor (AAL1)', { exact: true });
    await expect(tag).toHaveCSS('color', 'rgb(91, 97, 112)');
    await expect(tag).toHaveCSS('border-top-color', 'rgb(217, 221, 227)');

    for (const title of [
        'Choose a new password to carry on',
        'Add a second factor to carry on',
    ]) {
        const notice = page.getByRole('alert').filter({ hasText: title });
        await expect(notice).toHaveCSS('color', INK);
        await expect(notice.locator('svg').first()).toHaveCSS('color', INK);
    }
    await expectNoShieldsOrPadlocks(page);
});
