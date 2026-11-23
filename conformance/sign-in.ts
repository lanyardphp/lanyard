/**
 * How conformance/bridge.ts gets a browser past the IdP's sign-in pages: its
 * login form and its step-up challenge, the starter's (Keyring's) or a Breeze
 * app's (bin/ci/breeze-app). A module of its own, so a browser test can drive
 * it (tests/e2e/sso-conformance-bridge.spec.ts).
 */
import type { Page, Response } from '@playwright/test';
import { answerChallenge, IDP, signInOnIdp } from '../tests/e2e/sso';

export interface Account {
    email: string;
    password: string;
    totpSecret: string;
}

/**
 * Each new IdP session signs in as the next account, so a sign-in doesn't
 * wait for a TOTP window an earlier one used. A step-up is answered as the
 * account signed in.
 */
export class Accounts {
    #sessions = 0;
    #signedIn: Account;

    constructor(private readonly accounts: Account[]) {
        this.#signedIn = accounts[0];
    }

    next(): Account {
        this.#signedIn = this.accounts[this.#sessions++ % this.accounts.length];

        return this.#signedIn;
    }

    get signedIn(): Account {
        return this.#signedIn;
    }
}

/** How the person answers a host's login form and its step-up. */
export interface SignInPages {
    signIn(page: Page, account: Account): Promise<void>;
    confirm(page: Page, account: Account): Promise<void>;
}

/** The starter's: Keyring's login form with its TOTP challenge, and Keyring's step-up. */
export const keyringPages: SignInPages = {
    signIn: signInOnIdp,
    confirm: answerChallenge,
};

/** A Breeze app's: its login form and its password confirmation. */
export const breezePages: SignInPages = {
    async signIn(page, { email, password }) {
        await page.getByLabel('Email', { exact: true }).fill(email);
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Log in' }).click();
    },
    async confirm(page, { password }) {
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Confirm' }).click();
    },
};

/**
 * A step-up answered this often and still asked again is given up on. A
 * slow redirect can miss max_age=1's one second and land back on it, so it
 * gets the first answer and at most two more.
 */
const MOST_CHALLENGES = 3;

/**
 * A sign-in answered this often and still asked again is given up on: one
 * per visit is the norm, so the authorize endpoint sending the browser back
 * to the login form means the sign-in didn't stick.
 */
const MOST_SIGN_INS = 2;

export function isSignInPage(url: URL): boolean {
    return (
        url.origin === IDP &&
        (url.pathname.startsWith('/login') ||
            url.pathname.startsWith('/confirm'))
    );
}

/**
 * Answers the IdP's login form, as the next account, and its step-up
 * challenge (prompt=login, max_age), as the account signed in, until the
 * browser moves on.
 */
export async function signInWhenAsked(
    page: Page,
    accounts: Accounts,
    pages: SignInPages = keyringPages,
): Promise<void> {
    let signIns = 0;
    let challenges = 0;

    while (isSignInPage(new URL(page.url()))) {
        const login = new URL(page.url()).pathname.startsWith('/login');

        if (login && signIns++ === MOST_SIGN_INS) {
            throw new Error(
                `Still asked to sign in on ${page.url()} after ${MOST_SIGN_INS} answers.`,
            );
        }

        if (!login && challenges++ === MOST_CHALLENGES) {
            throw new Error(
                `Still asked to confirm on ${page.url()} after ${MOST_CHALLENGES} answers.`,
            );
        }

        await Promise.all([
            movedOnOrAskedAgain(page),
            login
                ? pages.signIn(page, accounts.next())
                : pages.confirm(page, accounts.signedIn),
        ]);
    }
}

/**
 * Once an answer is sent, the browser either leaves the sign-in pages or is
 * sent back to one from elsewhere (the authorize endpoint asking again).
 * Called before the answer, so neither is missed.
 */
function movedOnOrAskedAgain(page: Page): Promise<unknown> {
    return Promise.race([
        page.waitForURL((url) => !isSignInPage(url)),
        askedAgain(page),
    ]);
}

/** A sign-in page loaded by a redirect from outside the sign-in pages. */
async function askedAgain(page: Page): Promise<void> {
    await page.waitForResponse(isRedirectBackIn, { timeout: 0 });
    await page.waitForEvent('load');
}

function isRedirectBackIn(response: Response): boolean {
    const request = response.request();
    const from = request.redirectedFrom();

    return (
        request.isNavigationRequest() &&
        from !== null &&
        !isSignInPage(new URL(from.url())) &&
        isSignInPage(new URL(response.url()))
    );
}
