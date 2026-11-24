import { defineConfig, devices } from '@playwright/test';

/**
 * What a stranger installs: the example app signing in to the Breeze app
 * with Lanyard and to the starter kit, in docker compose
 * (bin/ci/release-e2e, which starts everything first).
 */
export default defineConfig({
    testDir: 'tests/e2e',
    testMatch: 'release-*.spec.ts',
    workers: 1,
    retries: 0,
    timeout: 120_000,
    reporter: 'list',
    // The run's own CA, which this browser doesn't know.
    use: { trace: 'retain-on-failure', ignoreHTTPSErrors: true },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
