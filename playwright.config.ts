import { defineConfig, devices } from '@playwright/test';
import { baseURL, env, port, server } from './tests/e2e/env';

export default defineConfig({
    testDir: 'tests/e2e',
    // The SSO and console specs run against the Valet hosts:
    // playwright.sso.config.ts.
    // The release specs run in compose: playwright.release.config.ts, and
    // the connector specs: playwright.providers.config.ts.
    testIgnore: [
        'sso-*.spec.ts',
        'console-*.spec.ts',
        'release-*.spec.ts',
        'connector-*.spec.ts',
    ],
    // One app and database, so one test at a time.
    workers: 1,
    retries: 0,
    reporter: process.env.CI ? 'github' : 'list',
    use: {
        baseURL,
        trace: 'retain-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: {
        command: 'tests/e2e/serve.sh',
        url: `${baseURL}/login`,
        env: { ...env, PORT: String(port), E2E_SERVER: server },
        timeout: 180_000,
        reuseExistingServer: false,
    },
});
