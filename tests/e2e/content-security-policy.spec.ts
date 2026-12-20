import { expect, test } from '@playwright/test';

/**
 * The suite runs with the shell's policy enforced (tests/e2e/serve.sh sets
 * CSP_ENFORCE), so every spec sees what a host that enforces it would: a
 * script or style the policy refuses breaks the page instead of being
 * reported.
 */
test('the app enforces its content security policy', async ({ page }) => {
    const response = await page.goto('/login');
    // Beside the frame-ancestors one every page sends.
    expect(await response!.headerValue('content-security-policy')).toContain(
        "script-src 'self'",
    );
    expect(
        await response!.headerValue('content-security-policy-report-only'),
    ).toBeNull();
});
