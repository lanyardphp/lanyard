import { expect, test, type Page } from '@playwright/test';
import { ALICE, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * Rotating the signing keys in the console: the key that was next signs
 * from then on, the JWKS gains a new next key and keeps the retired one,
 * and the rotation is audited as Two-Factor User's, a break-glass owner
 * throughout (lanyard:break-glass), as in console-shell.spec.ts.
 */
test.describe.configure({ mode: 'serial' });

let page: Page;

test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Rotating the signing keys',
    );
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, for the specs after.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    await logOutOfIdp(page, 'Two-Factor User');
    await page.close();
});

/** The kids the IdP publishes now. */
async function published(): Promise<string[]> {
    const response = await page.request.get(`${IDP}/oauth/jwks`);
    expect(response.ok()).toBe(true);

    return ((await response.json()).keys as { kid: string }[]).map(
        (key) => key.kid,
    );
}

const rows = () =>
    page.getByRole('region', { name: 'Signing keys' }).locator('tbody tr');

/** The kid of the key the page shows in this state. */
async function kidIn(state: 'Current' | 'Next'): Promise<string> {
    const row = rows().filter({ has: page.getByText(state, { exact: true }) });
    await expect(row).toHaveCount(1);

    return (await row.locator('td').first().textContent()) ?? '';
}

test('the signing key panel links to Signing keys', async () => {
    await page.goto(`${IDP}/admin/apps`);
    await page
        .getByRole('region', { name: 'Signing key' })
        .getByRole('link', { name: 'Signing keys' })
        .click();

    await expect(page).toHaveURL(`${IDP}/admin/keys`);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Signing keys' }),
    ).toBeVisible();
    await expect(
        page
            .getByRole('navigation', { name: 'Admin' })
            .getByRole('link', { name: 'Signing keys' }),
    ).toHaveAttribute('aria-current', 'page');
});

test('rotating makes the next key current, and the JWKS gains a key and keeps the retired one', async () => {
    const current = await kidIn('Current');
    const next = await kidIn('Next');
    const before = await published();
    expect(before).toEqual(expect.arrayContaining([current, next]));
    // Published an hour ago, as long as relying parties may cache the
    // JWKS: the console refuses to promote a younger next key.
    artisan(
        'idp',
        'tinker',
        '--execute',
        `DB::table(Lanyard\\Lanyard::table('signing_keys'))->where('kid', '${next}')->update(['created_at' => now()->subHour()]);`,
    );

    await page.getByRole('button', { name: 'Rotate keys…' }).click();
    const dialog = page.getByRole('dialog', {
        name: 'Rotate the signing keys?',
    });
    await expect(dialog).toContainText(next);
    await dialog.getByRole('button', { name: 'Rotate keys' }).click();

    await expect(dialog).toBeHidden();
    await expect.poll(() => kidIn('Current')).toBe(next);
    await expect(
        rows()
            .filter({ hasText: current })
            .getByText('Retired', { exact: true }),
    ).toBeVisible();
    const after = await published();
    expect(after).toContain(current);
    expect(after.filter((kid) => !before.includes(kid))).toEqual([
        await kidIn('Next'),
    ]);

    const output = artisan(
        'idp',
        'tinker',
        '--execute',
        `$row = DB::table(Lanyard\\Lanyard::table('audit_events'))->where('action', 'signing_key_rotated')->latest('id')->first();` +
            `echo json_encode(['actor' => App\\Models\\User::query()->find($row->actor_id)?->email, 'kid' => json_decode($row->details)->kid]);`,
    );
    expect(JSON.parse(output.match(/\{.*\}/)?.[0] ?? '{}')).toEqual({
        actor: ALICE.email,
        kid: next,
    });
});
