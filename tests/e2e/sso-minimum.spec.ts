import { expect, test } from '@playwright/test';
import {
    ALICE,
    APP_A,
    APP_B,
    IDP,
    answerChallenge,
    artisan,
    expectSignedOut,
    signInOnApp,
    travel,
} from './sso';

/** App B as bin/sso-demo registers it. */
const APP_B_ID = '019a9a00-0000-7000-8000-00000000000b';

/**
 * Past Keyring's keyring.sessions.levels.aal2.idle (1 hour), within the
 * session's own idle (2 hours): the IdP session goes on at aal1.
 */
const PAST_AAL2_IDLE = 61 * 60;

/**
 * App B's floor, never through lanyard:client, which would register app B
 * again and replace its secret (held only in app B's .env.b). It goes back
 * after each test: the suite runs with one worker, and a floor left at aal2
 * would hold every later spec at app B.
 */
test.afterEach(() => {
    artisan('idp', 'lanyard:client-settings', APP_B_ID, '--min-acr=none');
});

/**
 * Two-Factor User signs in at app A and app B with password and TOTP
 * (aal2), and the servers' clocks move past Keyring's aal2 idle, so their
 * IdP session goes on at aal1. Raising app B's floor to aal2 with
 * --apply-now signs them out of app B alone (its back-channel), and app B's
 * silent sign-in on the next visit gets login_required: at aal1 it would get
 * a code. App A and the IdP keep their sessions. Signing in at app B again
 * asks for nothing, yet the IdP has them prove aal2 (Keyring's confirm: TOTP
 * and password) before app B gets a code, and app B shows aal2. Signing out
 * of app B ends the IdP session.
 */
test('raising app B’s floor to aal2 now signs the person out of app B alone, and app B’s next sign-in has to prove aal2', async ({
    page,
}) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.goto(APP_B);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
    await expect(page.getByTestId('acr')).toHaveText('aal2');

    travel(PAST_AAL2_IDLE);
    artisan(
        'idp',
        'lanyard:client-settings',
        APP_B_ID,
        '--min-acr=aal2',
        '--apply-now',
    );

    await expectSignedOut(page, APP_B);
    await page.goto(APP_A);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    await page.goto(APP_B);
    await page.getByRole('link', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(new RegExp(`^${IDP}/confirm`));
    await answerChallenge(page, ALICE);

    await expect(page).toHaveURL(`${APP_B}/`);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
    await expect(page.getByTestId('acr')).toHaveText('aal2');

    await page.getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(`${APP_B}/`);
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible();
});
