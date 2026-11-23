import { expect, test } from '@playwright/test';
import { ALICE, APP_A, APP_B, IDP, signInOnIdp } from './sso';

test('all three hosts answer, and the IdP signs in the TOTP account', async ({
    page,
    request,
}) => {
    for (const host of [IDP, APP_A, APP_B]) {
        expect((await request.get(host)).status(), host).toBe(200);
    }

    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
});
