import { defineConfig, devices } from '@playwright/test';

/**
 * The connector against other OpenID providers (Keycloak and authentik), in
 * docker compose (bin/ci/providers, which starts everything first).
 */
export default defineConfig({
    testDir: 'tests/e2e',
    testMatch: 'connector-*.spec.ts',
    workers: 1,
    retries: 0,
    timeout: 120_000,
    reporter: 'list',
    // The run's own CA, which this browser doesn't know.
    use: { trace: 'retain-on-failure', ignoreHTTPSErrors: true },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
