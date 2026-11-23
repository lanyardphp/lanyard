import { expect, type Page, test } from '@playwright/test';
import { ALICE, APP_A, IDP, signInOnIdp } from './sso';

/**
 * Posts a form to the IdP from app A's own origin, as a relying party's page
 * would: no CSRF token of the IdP's, and, being cross-site, none of its
 * SameSite=Lax cookies either.
 */
async function postFromAppA(
    page: Page,
    action: string,
    fields: [string, string][],
): Promise<number> {
    await page.goto(`${APP_A}/up`);

    const answer = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' && response.url() === action,
    );

    await page.evaluate(
        ({ action, fields }) => {
            const form = Object.assign(document.createElement('form'), {
                method: 'post',
                action,
            });

            for (const [name, value] of fields) {
                form.append(
                    Object.assign(document.createElement('input'), {
                        type: 'hidden',
                        name,
                        value,
                    }),
                );
            }

            document.body.append(form);
            form.submit();
        },
        { action, fields },
    );
    const status = (await answer).status();

    // The answer arrives before the browser shows it: until the page has left
    // app A, a goto() would be interrupted by the form's own navigation.
    await page.waitForURL((url) => url.href !== `${APP_A}/up`);

    return status;
}

test('a sign-in request posted from app A ends signed in on app A', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    // App A starts a sign in (state, nonce and PKCE verifier in its own
    // session); where it would send the browser is the request to post.
    const start = await page.request.get(`${APP_A}/login`, { maxRedirects: 0 });
    const authorize = new URL(start.headers().location);

    expect(
        await postFromAppA(page, `${authorize.origin}${authorize.pathname}`, [
            ...authorize.searchParams,
        ]),
    ).toBe(303);

    // Straight back with a code: the IdP session survived the POST.
    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
});

test('RP-initiated logout takes a POST from app A', async ({ page }) => {
    expect(await postFromAppA(page, `${IDP}/oauth/logout`, [])).toBe(303);
    await expect(page).toHaveURL(`${IDP}/`);
});

test('a form posted from app A leaves the IdP session alone, and a posted logout reaches it', async ({
    page,
}) => {
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    const cookies = await page.context().cookies(IDP);

    // Any other page of the IdP's is refused before a session starts, so
    // the browser keeps its cookies (none replaced) and stays signed in.
    expect(await postFromAppA(page, `${IDP}/logout`, [])).toBe(403);
    expect(await page.context().cookies(IDP)).toEqual(cookies);
    await page.goto(`${IDP}/dashboard`);
    await expect(page).toHaveURL(`${IDP}/dashboard`);

    // RP-initiated logout without an ID token: the person signed in is asked
    // (README, "RP-initiated logout").
    const start = await page.request.get(`${APP_A}/login`, { maxRedirects: 0 });
    const clientId = new URL(start.headers().location).searchParams.get(
        'client_id',
    );

    expect(
        await postFromAppA(page, `${IDP}/oauth/logout`, [
            ['client_id', clientId ?? ''],
            ['post_logout_redirect_uri', APP_A],
        ]),
    ).toBe(303);
    await expect(
        page.getByRole('heading', { name: 'Sign out?' }),
    ).toBeVisible();
    await expect(page.getByText('App A asked to sign you out')).toBeVisible();

    await page.getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(`${APP_A}/`);
    await page.goto(`${IDP}/dashboard`);
    await expect(page).toHaveURL(`${IDP}/login`);
});
