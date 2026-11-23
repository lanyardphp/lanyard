import { expect, test } from '@playwright/test';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    answerChallenge,
    configureSp,
    serverNow,
    signInOnIdp,
    travel,
} from './sso';

const MAX_AGE = 15;

test.beforeAll(() =>
    configureSp('b', { OIDC_DANGER_ZONE_MAX_AGE: String(MAX_AGE) }),
);
test.afterAll(() => configureSp('b'));

test('the danger zone has the IdP verify again, and comes back with a fresh auth_time', async ({
    page,
}) => {
    await page.goto(APP_A);
    await page.getByRole('link', { name: 'Sign in' }).click();
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${APP_A}/`);

    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
    const before = Number(
        await page.getByTestId('auth-time').getAttribute('data-value'),
    );

    // Still signed in everywhere, but the verification is now too old for the danger zone.
    travel(MAX_AGE + 2);
    await page.getByRole('link', { name: 'Danger zone' }).click();

    await expect(page).toHaveURL(new RegExp(`^${IDP}/confirm`));
    await answerChallenge(page, ALICE);

    await expect(page).toHaveURL(`${APP_B}/danger-zone`);
    await expect(
        page.getByRole('heading', { name: 'Danger zone' }),
    ).toBeVisible();
    const after = Number(
        await page.getByTestId('auth-time').getAttribute('data-value'),
    );

    expect(after).toBeGreaterThan(before);
    expect(serverNow() / 1000 - after).toBeLessThan(MAX_AGE);
});
