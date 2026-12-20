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

test('the IdP enforces its content security policy', async ({ page }) => {
    const response = await page.goto(`${IDP}/login`);
    // Beside the frame-ancestors one every page sends.
    expect(await response!.headerValue('content-security-policy')).toContain(
        "script-src 'self'",
    );
    expect(
        await response!.headerValue('content-security-policy-report-only'),
    ).toBeNull();
});
