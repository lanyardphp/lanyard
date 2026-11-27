import { defineConfig, devices } from '@playwright/test';

/**
 * The SSO demo: the identity provider and both relying parties, served by
 * Valet at their own hostnames (never localhost ports, which would share
 * cookies and fake single sign-on), or by the same hostnames in docker
 * compose (bin/ci/e2e), with the admin console's specs. Nothing is started
 * here; see README.md.
 */
export default defineConfig({
    testDir: 'tests/e2e',
    testMatch: ['sso-*.spec.ts', 'console-*.spec.ts'],
    workers: 1,
    retries: 0,
    timeout: 120_000,
    reporter: 'list',
    // A host someone ran `valet secure` for has a certificate from Valet's
    // own CA, which this browser may not trust.
    use: { trace: 'retain-on-failure', ignoreHTTPSErrors: true },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
