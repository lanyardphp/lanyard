import { expect, test } from '@playwright/test';
import { emailedLink, mailSentSoFar } from './helpers';
import { ALICE, APP_A, SECOND, artisan, signInOnApp, signInOnIdp } from './sso';

test('invite by email in app A: the IdP mails the link, the invitee joins and is listed by name', async ({
    browser,
    page,
}) => {
    await signInOnApp(page, APP_A, ALICE);
    await page.getByRole('link', { name: 'Teams' }).click();
    await page.getByLabel('Name').fill('Platform');
    await page.getByRole('button', { name: 'Create team' }).click();
    await expect(page.getByRole('heading', { name: 'Platform' })).toBeVisible();
    const team = page.url();

    const mark = mailSentSoFar();
    await page.getByLabel('Email address').fill(SECOND.email);
    await page.getByRole('button', { name: 'Send invitation' }).click();
    await expect(page.getByRole('status')).toHaveText(
        `Invitation sent to ${SECOND.email}.`,
    );

    // The IdP sent it: MAIL_MAILER=log.
    const link = await emailedLink(
        new RegExp(`${APP_A.replace(/[.]/g, '\\.')}/invites/[A-Za-z0-9]+`),
        mark,
    );

    const invitee = await browser.newContext({ ignoreHTTPSErrors: true });
    const second = await invitee.newPage();
    await second.goto(link);
    await signInOnIdp(second, SECOND);
    await expect(second).toHaveURL(link);
    await second.getByRole('button', { name: 'Join Platform' }).click();
    await expect(second.getByRole('status')).toHaveText('You joined Platform.');
    await expect(second.getByTestId('members')).toContainText(
        'Second User (you)',
    );
    await expect(second.getByTestId('members')).toContainText(
        'Two-Factor User',
    );

    // The link was single use.
    await second.goto(link);
    await expect(
        second.getByText('This invitation was used already'),
    ).toBeVisible();
    await invitee.close();

    await page.goto(team);
    await expect(page.getByTestId('members')).toContainText('Second User');
    await expect(page.getByTestId('members')).toContainText(SECOND.email);

    // What app A has: subjects, and nothing about these people.
    const users = JSON.parse(
        artisan(
            'a',
            'tinker',
            '--execute',
            'echo json_encode(["columns" => Schema::getColumnListing("users"), "count" => DB::table("users")->count()]);',
        ),
    );
    expect(users.columns).toEqual(['id', 'sub', 'created_at', 'updated_at']);
    expect(users.count).toBe(2);
});
