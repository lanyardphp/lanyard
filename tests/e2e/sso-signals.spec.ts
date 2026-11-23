import {
    createPrivateKey,
    generateKeyPairSync,
    randomBytes,
    randomUUID,
    sign,
    type KeyObject,
} from 'node:crypto';
import { readFileSync } from 'node:fs';
import {
    expect,
    test,
    type APIRequestContext,
    type Browser,
    type Page,
} from '@playwright/test';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    SP_PATH,
    artisan,
    expectSignedOut,
    serverNow,
    signInOnApp,
    signInOnIdp,
} from './sso';

/** App B as bin/sso-demo registers it. */
const APP_B_ID = '019a9a00-0000-7000-8000-00000000000b';

/**
 * App B as bin/sso-demo registers it, under the secret in its env file, with
 * or without its back-channel logout URI. Without it, only its security
 * event stream (SSF push, also bin/sso-demo's) can sign it out.
 */
function registerAppB(backChannel: boolean): void {
    const secret = readFileSync(`${SP_PATH}/.env.b`, 'utf8').match(
        /^OIDC_CLIENT_SECRET=(.*)$/m,
    )![1];

    artisan(
        'idp',
        'lanyard:client',
        'App B',
        `--id=${APP_B_ID}`,
        `--secret=${secret}`,
        `--redirect-uri=${APP_B}/auth/callback`,
        `--post-logout-redirect-uri=${APP_B}`,
        ...(backChannel
            ? [`--backchannel-logout-uri=${APP_B}/api/oidc/backchannel-logout`]
            : []),
        '--scope=openid',
        '--scope=email',
        '--scope=profile',
        '--scope=directory.read',
        '--scope=directory.invite',
        '--client-credentials',
        '--no-interaction',
    );
}

test.beforeAll(() => registerAppB(false));
test.afterAll(() => registerAppB(true));

/** End every IdP session of theirs but one, in Settings → Security on another device. */
async function endTheirOtherSessions(
    browser: Browser,
    person: { email: string; password: string; totpSecret: string },
): Promise<void> {
    const other = await browser.newContext({ ignoreHTTPSErrors: true });
    const admin = await other.newPage();
    await admin.goto(`${IDP}/login`);
    await signInOnIdp(admin, person);
    await expect(admin).toHaveURL(`${IDP}/dashboard`);
    await admin.goto(`${IDP}/settings/security`);
    const end = admin.getByRole('button', { name: 'End session' });
    await expect(end.first()).toBeVisible();
    while ((await end.count()) > 0) {
        const count = await end.count();
        await end.first().click();
        await expect(end).toHaveCount(count - 1);
    }
    await other.close();
}

test('ending the IdP session signs app B out through CAEP', async ({
    browser,
    page,
}) => {
    await signInOnApp(page, APP_B, ALICE);

    await endTheirOtherSessions(browser, ALICE);

    await expectSignedOut(page, APP_B);
});

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * Someone of their own for changing a password, so the seeded accounts keep
 * theirs: an authenticator app, and Engineering, so they may use app B.
 */
function createPerson(): {
    email: string;
    password: string;
    totpSecret: string;
} {
    const person = {
        email: `signals-${randomUUID()}@keyring.test`,
        password: 'password',
        totpSecret: [...randomBytes(32)]
            .map((byte) => BASE32[byte % 32])
            .join(''),
    };

    artisan(
        'idp',
        'tinker',
        '--execute',
        `$user = App\\Models\\User::factory()->create(['name' => 'Signals Person', 'email' => '${person.email}']);` +
            `Keyring\\Models\\Authenticator::factory()->totp('${person.totpSecret}')->default()->for($user, 'authenticatable')->create();`,
    );
    artisan('idp', 'lanyard:member', 'add', 'engineering', person.email);

    return person;
}

/**
 * On another device, as the IdP keeps the session the password changes in
 * (app B would sign in again silently there) and signs out every other.
 */
test('changing the password signs app B out through CAEP', async ({
    browser,
    page,
}) => {
    const person = createPerson();
    await signInOnApp(page, APP_B, person);

    const other = await browser.newContext({ ignoreHTTPSErrors: true });
    const settings = await other.newPage();
    await settings.goto(`${IDP}/login`);
    await signInOnIdp(settings, person);
    await expect(settings).toHaveURL(`${IDP}/dashboard`);
    await settings.goto(`${IDP}/settings/security`);
    await settings.getByRole('button', { name: 'Change', exact: true }).click();
    await settings.getByLabel('Current password').fill(person.password);
    await settings
        .getByLabel('New password', { exact: true })
        .fill('a new passphrase long enough');
    await settings
        .getByLabel('Confirm new password')
        .fill('a new passphrase long enough');
    await settings.getByRole('button', { name: 'Save' }).click();
    await expect(settings.getByLabel('Current password')).toBeHidden();
    await other.close();

    await expectSignedOut(page, APP_B);
});

/** The demo signal sender (bin/sso-demo), a security vendor naming people by email. */
const SENDER = 'https://demo-sender.example';
/** The private half of its test-only key pair; the public half is its JWKS. */
const SENDER_KEY = createPrivateKey(
    readFileSync('tests/e2e/fixtures/signal-sender.key'),
);
const SESSION_REVOKED =
    'https://schemas.openid.net/secevent/caep/event-type/session-revoked';

/** A SET saying the person's sessions were revoked, signed RS256 with the key. */
function sessionRevoked(email: string, key: KeyObject): string {
    const now = Math.floor(serverNow() / 1000);
    const part = (value: object) =>
        Buffer.from(JSON.stringify(value)).toString('base64url');
    const input = `${part({ alg: 'RS256', typ: 'secevent+jwt', kid: 'demo-sender-1' })}.${part(
        {
            iss: SENDER,
            aud: IDP,
            iat: now,
            jti: randomUUID(),
            sub_id: { format: 'email', email },
            events: { [SESSION_REVOKED]: { event_timestamp: now } },
        },
    )}`;

    return `${input}.${sign('sha256', Buffer.from(input), key).toString('base64url')}`;
}

/** Push a SET to the IdP (RFC 8935). */
function push(request: APIRequestContext, set: string) {
    return request.post(`${IDP}/oauth/signals`, {
        headers: {
            'Content-Type': 'application/secevent+jwt',
            Accept: 'application/json',
        },
        data: set,
    });
}

async function signInOnBoth(page: Page): Promise<void> {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
}

test('a SET from the demo sender signs the person out of app A and app B', async ({
    page,
    request,
}) => {
    await signInOnBoth(page);

    const response = await push(
        request,
        sessionRevoked(ALICE.email, SENDER_KEY),
    );
    expect(response.status()).toBe(202);

    await expectSignedOut(page, APP_A);
    await expectSignedOut(page, APP_B);
    await page.goto(`${IDP}/dashboard`);
    await expect(page).toHaveURL(`${IDP}/login`);
});

test('a SET signed with a key the sender never registered is refused', async ({
    page,
    request,
}) => {
    await signInOnBoth(page);
    const { privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });

    const response = await push(
        request,
        sessionRevoked(ALICE.email, privateKey),
    );
    expect(response.status()).toBe(400);
    expect(await response.json()).toMatchObject({ err: 'invalid_key' });

    await page.goto(APP_A);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
});
