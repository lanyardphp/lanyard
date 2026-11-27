import { expect, type Page, test } from '@playwright/test';
import {
    createUser,
    expectSignInParts,
    signInWithPassword,
    signInWithTwoFactors,
} from './helpers';

/** The ridge field: the logo's arches drawn behind the sign-in card. */
const ridgeField = (page: Page) => page.locator('[data-slot="ridge-field"]');

test('only the sign-in page stands on the ridge field', async ({ page }) => {
    await page.goto('/login');

    await expect(ridgeField(page)).toHaveAttribute('aria-hidden', 'true');
    await expect(ridgeField(page).locator('path')).toHaveCount(10);
    await expect(ridgeField(page)).toHaveCSS('pointer-events', 'none');
    await expect(page.getByRole('group', { name: 'Theme' })).toBeVisible();
    await expect(page.getByText('Runs on Lanyard')).toBeVisible();

    await page.goto('/forgot-password');
    await expect(
        page.getByRole('heading', { name: 'Forgot password' }),
    ).toBeVisible();
    await expect(ridgeField(page)).toHaveCount(0);
});

test('the other sign-in pages are made of the sign-in page’s parts', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Work email').fill('someone@keyring.test');
    await page.getByRole('button', { name: 'Continue' }).click();
    await expectSignInParts(page);

    await page.goto('/register');
    await expectSignInParts(page);
    await expect(page.getByLabel('Work email')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();

    await page.goto('/forgot-password');
    await expectSignInParts(page);
    await expect(page.getByLabel('Work email')).toBeVisible();
    await expect(page.getByRole('link', { name: 'sign in' })).toBeVisible();

    await page.goto('/reset-password/token?email=someone%40keyring.test');
    await expectSignInParts(page);
    await expect(page.getByLabel('Work email')).toHaveValue(
        'someone@keyring.test',
    );
});

test('the person header says which page is open', async ({ page }) => {
    const user = createUser({ twoFactor: true });
    await signInWithTwoFactors(page, user);

    const nav = page.getByRole('navigation', { name: 'Account' });
    const apps = nav.getByRole('link', { name: 'Your apps' });
    const security = nav.getByRole('link', { name: 'Security' });
    const agents = nav.getByRole('link', { name: 'Agents' });

    await expect(apps).toHaveAttribute('aria-current', 'page');
    await expect(security).not.toHaveAttribute('aria-current');
    await expect(agents).not.toHaveAttribute('aria-current');

    await agents.click();
    await expect(page).toHaveURL(/\/agents$/);
    await expect(agents).toHaveAttribute('aria-current', 'page');
    await expect(apps).not.toHaveAttribute('aria-current');

    await security.click();
    await expect(page).toHaveURL(/\/settings\/security/);
    await expect(security).toHaveAttribute('aria-current', 'page');
    await expect(agents).not.toHaveAttribute('aria-current');

    // The current page is underlined in Signal Blue, the others aren't.
    await expect(security).toHaveCSS(
        'border-bottom-color',
        'rgb(43, 123, 255)',
    );
    await expect(apps).toHaveCSS('border-bottom-color', 'rgba(0, 0, 0, 0)');
});

test('hovering Security in the person header fetches nothing ahead, it may ask for a fresh sign-in', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInWithTwoFactors(page, user);
    await page.clock.install();

    const prefetched: string[] = [];
    page.on('request', (request) => {
        if (request.headers()['purpose'] === 'prefetch') {
            prefetched.push(new URL(request.url()).pathname);
        }
    });
    const nav = page.getByRole('navigation', { name: 'Account' });

    await nav.getByRole('link', { name: 'Security' }).hover();
    await page.clock.runFor(1000);

    // The other links still prefetch; Agents' request comes after any
    // Security one would have.
    const agentsPrefetch = page.waitForRequest(
        (request) =>
            request.headers()['purpose'] === 'prefetch' &&
            new URL(request.url()).pathname === '/agents',
    );
    await nav.getByRole('link', { name: 'Agents' }).hover();
    await page.clock.runFor(1000);
    await agentsPrefetch;

    expect(prefetched).toEqual(['/agents']);
});

test('on a phone the person header keeps every link in reach without scrolling sideways', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 740 });
    const user = createUser({ twoFactor: true });
    await signInWithTwoFactors(page, user);

    const nav = page.getByRole('navigation', { name: 'Account' });
    for (const name of ['Your apps', 'Security', 'Agents']) {
        await expect(nav.getByRole('link', { name })).toBeInViewport();
    }
    await expect(page.getByRole('group', { name: 'Theme' })).toBeInViewport();

    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow).toBe(0);

    await page.getByRole('button', { name: user.name }).click();
    await expect(
        page.getByRole('menuitem', { name: 'Settings' }),
    ).toBeVisible();
});

test('the launcher says when and how this session signed in, and its level in a neutral tag', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInWithTwoFactors(page, user);

    const session = page.getByRole('region', { name: 'Your session' });
    await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
    await expect(session.getByRole('heading', { level: 1 })).toHaveText(
        /^Good (morning|afternoon|evening), E2E$/,
    );
    await expect(session.getByRole('img', { name: 'Signed in' })).toBeVisible();
    await expect(session).toContainText(
        /Signed in at \d\d:\d\d with your password and authenticator app/,
    );

    // Two factors is an "on" tag: link-blue words on the wash, no border.
    const tag = session.getByText('Two factors (AAL2)', { exact: true });
    await expect(tag).toHaveCSS('color', 'rgb(30, 102, 216)');
    await expect(tag).toHaveCSS('border-top-color', 'rgba(0, 0, 0, 0)');
});

test('the security page’s fields and buttons are 44 px targets', async ({
    page,
}) => {
    const user = createUser({ twoFactor: true });
    await signInWithTwoFactors(page, user);

    await page.goto('/settings/security');
    await expectSignInParts(page);

    await page.getByRole('button', { name: 'Change' }).click();
    await expect(page.getByLabel('Current password')).toBeVisible();
    await expectSignInParts(page);
});

test('in dark mode the code boxes on the two-factor challenge keep their outline', async ({
    page,
}) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    const user = createUser({ twoFactor: true });
    await signInWithPassword(page, user.email, user.password);

    // The field and the card are the same paper in dark mode, so the
    // field line is what shows where each box is.
    const box = page.locator('[data-slot="code-box"]').first();
    await expect(box).toHaveCSS('border-top-width', '1px');
    await expect(box).toHaveCSS('border-top-color', 'rgb(98, 104, 117)');
});
