import { expect, test } from '@playwright/test';
import { ALICE, APP_A, APP_B, artisan, signInOnIdp } from './sso';

test('sign in on app A, then app B signs in without a form', async ({
    page,
}) => {
    await page.goto(APP_A);
    await page.getByRole('link', { name: 'Sign in' }).click();
    await signInOnIdp(page, ALICE);

    await expect(page).toHaveURL(`${APP_A}/`);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');
    await expect(page.getByTestId('acr')).toHaveText('aal2');

    await page.goto(APP_B);
    await expect(page).toHaveURL(`${APP_B}/`);
    await expect(page.getByTestId('name')).toHaveText('Two-Factor User');

    const users = (where: 'a' | 'b') =>
        JSON.parse(
            artisan(
                where,
                'tinker',
                '--execute',
                'echo json_encode(["columns" => Schema::getColumnListing("users"), "rows" => DB::table("users")->get()]);',
            ),
        );
    const a = users('a');
    const b = users('b');

    // Exactly one row each on fresh databases (sso-demo.spec.ts checks
    // that); other specs may have added people since.
    for (const app of [a, b]) {
        expect(app.columns).toEqual(['id', 'sub', 'created_at', 'updated_at']);
        expect(app.rows.length).toBeGreaterThan(0);
    }
    const subsOfA = a.rows.map((row: { sub: string }) => row.sub);
    for (const row of b.rows) {
        expect(subsOfA).not.toContain(row.sub);
    }
});
