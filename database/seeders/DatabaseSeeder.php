<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Keyring\Models\Authenticator;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use RuntimeException;

/**
 * The demo's accounts, with the passwords, TOTP secrets and recovery codes
 * README.md and the welcome page publish. The demo's apps are registered by
 * bin/sso-demo.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Where the demo accounts may exist: developing, the PHP tests, and the
     * example's throwaway browser-test app (tests/e2e/serve.sh). Anywhere
     * else, anyone who read README.md could sign in with them.
     */
    public const array ENVIRONMENTS = ['local', 'testing', 'e2e'];

    /**
     * The authenticator app secret for the two-factor demo account. Add it to
     * any authenticator app.
     */
    public const TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /**
     * In the form Keyring makes them: 26 base32 characters (a-z and 2-7),
     * typed with or without the dashes. Anything shorter is refused.
     */
    /** The SSO demo's second person, invited to a team by the first. */
    public const SECOND_TOTP_SECRET = 'KRUGKIDROVUWG2ZAMJZG653OEBTG66BA';

    /**
     * Every standard profile claim (OIDC Core 5.1) for the two-factor
     * account, and the conformance suite's accounts (ConformanceSeeder): the
     * suite expects the profile scope to release them all.
     */
    public const array PROFILE_CLAIMS = [
        'given_name' => 'Two-Factor',
        'family_name' => 'User',
        'middle_name' => 'Demo',
        'nickname' => '2FA',
        'preferred_username' => '2fa',
        'profile' => 'https://example.com/2fa',
        'picture' => 'https://example.com/2fa.png',
        'website' => 'https://example.com',
        'gender' => 'female',
        'birthdate' => '1990-03-14',
        'zoneinfo' => 'Europe/Amsterdam',
        'locale' => 'en-GB',
    ];

    public const RECOVERY_CODES = [
        'demo-code-aaaa-aaaa-aaaa-aaaa-aa',
        'demo-code-bbbb-bbbb-bbbb-bbbb-bb',
        'demo-code-cccc-cccc-cccc-cccc-cc',
        'demo-code-dddd-dddd-dddd-dddd-dd',
    ];

    public function run(Groups $groups, Members $members): void
    {
        if (! app()->environment(self::ENVIRONMENTS)) {
            throw new RuntimeException('The demo accounts have published passwords and TOTP secrets, so they\'re only seeded with APP_ENV='.implode(', ', self::ENVIRONMENTS).'.');
        }

        // Password only. Everyone needs a second factor here, so signing in
        // lands on Settings → Security until a passkey, a security key or an
        // authenticator app is added. Both accounts are verified (the factory
        // sees to that): an unverified one can't sign in at all.
        User::factory()->create([
            'name' => 'Demo User',
            'email' => 'demo@keyring.test',
        ]);

        // Already has an authenticator app and recovery codes, so signing in
        // asks for a second step. They're dated a month back: Keyring only
        // lets a second factor stand in for the old address's confirmation
        // of an email change once the account has had it a while
        // (keyring.email_changes.established_after, a week by default).
        $user = User::factory()->create([
            'name' => 'Two-Factor User',
            'email' => '2fa@keyring.test',
            'profile_claims' => self::PROFILE_CLAIMS,
        ]);

        $established = ['created_at' => now()->subMonth()];

        // Last used for yesterday's sign in in ActivitySeeder's history.
        Authenticator::factory()->totp(self::TOTP_SECRET)->default()->for($user, 'authenticatable')->create([...$established, 'last_used_at' => now()->subDay()->setTime(10, 20)]);
        Authenticator::factory()->recoveryCodes(self::RECOVERY_CODES)->for($user, 'authenticatable')->create($established);

        // A month of sign ins and changes for Settings → Security to show.
        (new ActivitySeeder)->run($user);

        // The SSO demo's invitee: an authenticator app too, so signing in to
        // a relying party doesn't stop at adding a second factor.
        $invitee = User::factory()->create([
            'name' => 'Second User',
            'email' => 'second@keyring.test',
        ]);

        Authenticator::factory()->totp(self::SECOND_TOTP_SECRET)->default()->for($invitee, 'authenticatable')->create($established);

        // Who may use which demo app: bin/sso-demo lets Staff use app A and
        // Engineering app B, so Second User may use app A and not app B.
        $groups->create('staff', 'Staff', actorId: null);
        $groups->create('engineering', 'Engineering', actorId: null);

        foreach (['2fa@keyring.test', 'second@keyring.test', 'demo@keyring.test'] as $email) {
            $members->add('staff', $email, expires: null, actorId: null);
        }

        foreach (['2fa@keyring.test', 'demo@keyring.test'] as $email) {
            $members->add('engineering', $email, expires: null, actorId: null);
        }

        $this->command?->table(['Account', 'Password', 'Second factor'], [
            ['demo@keyring.test', 'password', 'none yet: signing in asks for one to be added'],
            ['2fa@keyring.test', 'password', 'TOTP secret '.self::TOTP_SECRET.', recovery codes '.implode(' ', self::RECOVERY_CODES)],
            ['second@keyring.test', 'password', 'TOTP secret '.self::SECOND_TOTP_SECRET],
        ]);
    }
}
