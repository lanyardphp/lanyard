import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import { ALICE, IDP, artisan, logOutOfIdp, signInOnIdp } from './sso';

/**
 * The console's activity. A group made for this run gains Demo User (from
 * the shell), so the Access chip has a row of it. Two-Factor User, a
 * break-glass owner (as in console-shell.spec.ts), filters by chip and
 * exports the Access chip's rows as CSV and as JSON Lines; each export is
 * then a row of its own, made by them.
 */
test.describe.configure({ mode: 'serial' });

const GROUP = `activity-${randomUUID().slice(0, 8)}`;
const ADMIN = 'Two-Factor User';
const ADDED = `Member added · Demo User · ${GROUP}`;

let page: Page;

const chip = (name: string) =>
    page
        .getByRole('navigation', { name: 'Filter activity' })
        .getByRole('link', { name, exact: true });

const strip = () => page.getByRole('group', { name: 'Activity, newest first' });

/** Click an export button; the file's name and text. */
async function exported(
    format: 'CSV' | 'JSON Lines',
): Promise<{ name: string; text: string }> {
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: `Export ${format}` }).click();
    const file = await download;

    return {
        name: file.suggestedFilename(),
        text: readFileSync(await file.path(), 'utf8'),
    };
}

test.beforeAll(async ({ browser }) => {
    artisan('idp', 'lanyard:group', 'create', GROUP);
    artisan('idp', 'lanyard:member', 'add', GROUP, 'demo@keyring.test');

    page = await browser.newPage();
    await page.goto(`${IDP}/login`);
    await signInOnIdp(page, ALICE);
    await expect(page).toHaveURL(`${IDP}/dashboard`);
    artisan(
        'idp',
        'lanyard:break-glass',
        ALICE.email,
        '--reason=Reading the activity',
    );
});

test.afterAll(async () => {
    // Revoking ends the activation; then the eligibility bin/sso-demo
    // grants goes back, and the group goes, for the specs after.
    artisan('idp', 'lanyard:admin', 'revoke', ALICE.email, 'owner');
    artisan('idp', 'lanyard:admin', 'grant', ALICE.email, 'owner');
    artisan('idp', 'lanyard:group', 'delete', GROUP);
    await logOutOfIdp(page, ADMIN);
    await page.close();
});

test('the chips filter the activity', async () => {
    await page.goto(`${IDP}/admin/activity`);
    await expect(chip('All')).toHaveAttribute('aria-current', 'page');
    await expect(strip()).toContainText(ADDED);
    await expect(strip()).toContainText(`Break-glass activated · ${ADMIN}`);

    await chip('Access').click();
    await expect(page).toHaveURL(`${IDP}/admin/activity?kind=access`);
    await expect(chip('Access')).toHaveAttribute('aria-current', 'page');
    await expect(strip()).toContainText(ADDED);
    await expect(strip()).not.toContainText('Break-glass activated');

    await chip('Sign-ins').click();
    await expect(chip('Sign-ins')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByText(ADDED)).toHaveCount(0);
});

test('an owner exports what the Access chip reads as CSV and as JSON Lines, each audited', async () => {
    await page.goto(`${IDP}/admin/activity?kind=access`);

    const csv = await exported('CSV');

    expect(csv.name).toMatch(/^activity-access-\d{8}-\d{6}\.csv$/);
    const rows = csv.text.trim().split('\r\n');
    expect(rows[0]).toBe(
        '"id","occurred_at","actor_id","action","user_id","client_id","group_id","reason","details"',
    );
    expect(
        rows.filter(
            (row) => row.includes('"member_added"') && row.includes(GROUP),
        ),
    ).toHaveLength(1);
    expect(
        rows.filter((row) => row.includes('"break_glass_activated"')),
    ).toEqual([]);

    const jsonl = await exported('JSON Lines');

    expect(jsonl.name).toMatch(/^activity-access-\d{8}-\d{6}\.jsonl$/);
    const lines: { action: string; details: { group?: string } }[] = jsonl.text
        .trim()
        .split('\n')
        .map((line) => JSON.parse(line));
    expect(
        lines.filter(
            (line) =>
                line.action === 'member_added' && line.details.group === GROUP,
        ),
    ).toHaveLength(1);
    expect(lines.map((line) => line.action)).not.toContain(
        'break_glass_activated',
    );

    await chip('All').click();
    await expect(strip()).toContainText(
        `Activity exported · csv · by ${ADMIN}`,
    );
    await expect(strip()).toContainText(
        `Activity exported · jsonl · by ${ADMIN}`,
    );
});
