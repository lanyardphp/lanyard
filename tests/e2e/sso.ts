import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { expect, type Page } from '@playwright/test';
import { totp } from './helpers';

/**
 * Where these run: against Valet by default, or wherever the E2E_* variables
 * point (the compose environment sets them all, tests/e2e/compose). The
 * relying party is where bin/ci/sso-app-path finds it.
 */
export const SP_PATH =
    process.env.E2E_SP_PATH ??
    execFileSync('bin/ci/sso-app-path', { encoding: 'utf8' }).trim();

/** APP_URL as bin/sso-demo wrote it: http, or https where Valet secures the host. */
function appUrl(file: string): string {
    const url = readFileSync(file, 'utf8').match(/^APP_URL=(.*)$/m)?.[1];

    if (!url) {
        throw new Error(`No APP_URL in ${file}: run bin/sso-demo first.`);
    }

    return url.replace(/^"|"$/g, '').replace(/\/$/, '');
}

export const IDP = process.env.E2E_IDP_URL ?? appUrl('.env');
export const APP_A = process.env.E2E_APP_A_URL ?? appUrl(`${SP_PATH}/.env`);
export const APP_B = process.env.E2E_APP_B_URL ?? appUrl(`${SP_PATH}/.env.b`);

/** The invitee (DatabaseSeeder::SECOND_TOTP_SECRET). */
export const SECOND = {
    email: 'second@keyring.test',
    password: 'password',
    totpSecret: 'KRUGKIDROVUWG2ZAMJZG653OEBTG66BA',
};

/** The seeded two-factor account (DatabaseSeeder). */
export const ALICE = {
    email: '2fa@keyring.test',
    password: 'password',
    totpSecret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
};

/**
 * How many seconds ahead of the real clock the IdP and both apps run
 * (`php artisan test-clock`, honoured with APP_ENV=local): these tests move
 * time forward instead of waiting for it. Only Laravel's clock moves, and
 * every rule (TOTP window, replay, freshness, expiry) still holds against it.
 */
function clockOffset(): number {
    return Number(artisan('idp', 'test-clock'));
}

/**
 * All three together: an app refuses an ID token issued in its future. App A
 * and app B share one checkout, and so one clock.
 */
function setClockOffset(seconds: number): void {
    artisan('a', 'test-clock', String(seconds));
    artisan('idp', 'test-clock', String(seconds));
}

/** The servers' time, in milliseconds. */
export function serverNow(): number {
    return Date.now() + clockOffset() * 1000;
}

/** Move the servers' clocks forward. */
export function travel(seconds: number): void {
    setClockOffset(clockOffset() + seconds);
}

/**
 * The last 30-second window (on the servers' clock) each secret's code was
 * used in, kept in a file: Playwright starts a new worker after a failure,
 * and Keyring refuses a code it has already accepted, even from an earlier
 * test.
 */
const USED = `${tmpdir()}/lanyard-e2e-totp.json`;

function usedWindows(): Record<string, number> {
    return existsSync(USED) ? JSON.parse(readFileSync(USED, 'utf8')) : {};
}

/**
 * A TOTP code from a 30-second window no earlier code for this secret used,
 * with at least 3 seconds of it left, so the code is still current when it
 * arrives. When the servers' current window won't do, their clocks move to
 * the start of the next one instead of waiting for it.
 */
export function nextTotp(secret: string): string {
    const now = serverNow();
    const window = Math.floor(now / 30_000);
    const usable =
        window > (usedWindows()[secret] ?? 0) &&
        30_000 - (now % 30_000) >= 3_000;
    const at = usable ? now : moveToWindow(window + 1);

    writeFileSync(
        USED,
        JSON.stringify({ ...usedWindows(), [secret]: Math.floor(at / 30_000) }),
    );

    return totp(secret, at);
}

/** Move the servers' clocks to the start of a 30-second window; their time then. */
function moveToWindow(window: number): number {
    const offset = Math.ceil((window * 30_000 - Date.now()) / 1000);
    setClockOffset(offset);

    return Date.now() + offset * 1000;
}

/** Answer the IdP's login form (and its TOTP challenge) on whatever page shows it. */
export async function signInOnIdp(
    page: Page,
    user: { email: string; password: string; totpSecret: string },
): Promise<void> {
    await expect(page).toHaveURL(new RegExp(`^${IDP}/login`));
    const password = page.getByLabel('Password', { exact: true });
    await page.getByLabel('Work email').fill(user.email);
    // The email comes first, unless a login_hint filled it in already.
    if (!(await password.isVisible())) {
        await page.getByRole('button', { name: 'Continue' }).click();
    }
    await password.fill(user.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await answerTotp(page, user.totpSecret);
}

/**
 * Log out of the IdP from the header's menu, which ends the session there,
 * so a spec leaves no IdP session behind: sso-demo.spec.ts counts Two-Factor
 * User's.
 */
export async function logOutOfIdp(page: Page, name: string): Promise<void> {
    await page.goto(`${IDP}/dashboard`);
    await page.getByRole('button', { name, exact: true }).click();
    await page.getByRole('menuitem', { name: 'Log out' }).click();
    await expect(page).toHaveURL(`${IDP}/`);
}

export async function answerTotp(page: Page, secret: string): Promise<void> {
    await page
        .getByLabel('Code from your authenticator app')
        .fill(nextTotp(secret));
    await page.getByRole('button', { name: 'Verify' }).click();
}

/**
 * Run artisan in the IdP (cwd) or the SP (A, or B with --env=b): `php artisan`
 * in the checkout, or the command in E2E_ARTISAN_IDP or E2E_ARTISAN_SP.
 */
export function artisan(where: 'idp' | 'a' | 'b', ...args: string[]): string {
    const command =
        (where === 'idp'
            ? process.env.E2E_ARTISAN_IDP
            : process.env.E2E_ARTISAN_SP) ?? 'php artisan';
    const [program, ...prefix] = command.trim().split(/\s+/);
    const cwd = where === 'idp' ? process.cwd() : SP_PATH;
    const extra = where === 'b' ? ['--env=b'] : [];

    return execFileSync(program, [...prefix, ...args, ...extra], {
        cwd,
        encoding: 'utf8',
        // Never the caller's: each checkout's env file says (an empty one
        // would leave Laravel no environment at all).
        env: { ...process.env, APP_ENV: undefined },
    });
}

/**
 * Answer the IdP's step-up (Keyring's confirm page: "Confirm it's you", or
 * "<app> needs a recent check" for an app's authorize request): a fresh
 * verification meets the sign-in policy, so the authenticator app and the
 * password, in whichever order it asks.
 */
export async function answerChallenge(
    page: Page,
    user: { password: string; totpSecret: string },
): Promise<void> {
    await expect(
        page.getByRole('heading', {
            name: /^Confirm it’s you$|needs a recent check$/,
        }),
    ).toBeVisible();

    const code = page.getByLabel('Code from your authenticator app');
    const password = page.getByLabel('Password', { exact: true });

    for (let step = 0; step < 2; step++) {
        await expect(code.or(password)).toBeVisible();

        if (await code.isVisible()) {
            await answerTotp(page, user.totpSecret);
            await expect(code).toBeHidden({ timeout: 10_000 });
        } else {
            await password.fill(user.password);
            await page.getByRole('button', { name: 'Continue' }).click();
            await expect(password).toBeHidden({ timeout: 10_000 });
        }

        if (!new URL(page.url()).pathname.startsWith('/confirm')) {
            return;
        }
    }
}

const MARK = '# Set by an SSO browser test until it ends:';

/**
 * Run app A or B with extra env settings, or with none to put its env file
 * back. PHP-FPM reads the file on every request (no config cache here).
 */
export function configureSp(
    where: 'a' | 'b',
    settings: Record<string, string> = {},
): void {
    const file = `${SP_PATH}/${where === 'b' ? '.env.b' : '.env'}`;
    const [original] = readFileSync(file, 'utf8').split(MARK);
    const lines = Object.entries(settings).map(
        ([key, value]) => `${key}=${value}`,
    );

    writeFileSync(
        file,
        lines.length
            ? `${original.trimEnd()}\n${MARK}\n${lines.join('\n')}\n`
            : `${original.trimEnd()}\n`,
    );
}

/** Sign in on an app through the IdP (login form plus TOTP), from its home page. */
export async function signInOnApp(
    page: Page,
    app: string,
    user: { email: string; password: string; totpSecret: string },
): Promise<void> {
    await page.goto(app);
    await page.getByRole('link', { name: 'Sign in' }).click();
    await signInOnIdp(page, user);
    await expect(page).toHaveURL(`${app}/`);
}

/** The app's home page shows its sign-in button: nobody is signed in. */
export async function expectSignedOut(page: Page, app: string): Promise<void> {
    await page.goto(app);
    await expect(page).toHaveURL(`${app}/`);
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
    await expect(page.getByTestId('name')).toHaveCount(0);
}
