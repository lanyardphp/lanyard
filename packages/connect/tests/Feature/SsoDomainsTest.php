<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Lanyard\Connect\SsoDomains;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\Fixtures\User;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * SSO required per email domain: company.com signs in through the provider
 * named company only, beside the app's own password login.
 */
#[DefineEnvironment('withCompanyAndOtherProviders')]
class SsoDomainsTest extends TestCase
{
    private FakeIdp $company;

    private FakeIdp $other;

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);

        $this->definePasswordLogin();
    }

    protected function withCompanyAndOtherProviders(Application $app): void
    {
        $app['config']->set('lanyard-connect.providers.company', []);
        $app['config']->set('lanyard-connect.providers.other', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = new FakeIdp('company', 'https://idp.company.com');
        $this->other = new FakeIdp('other', 'https://other.example', ['link_by_verified_email' => true]);
        config(['lanyard-connect.domains' => ['Company.com' => 'company']]);
    }

    #[Test]
    public function an_email_at_an_sso_domain_goes_straight_to_its_provider(): void
    {
        $query = $this->authorizeQuery($this->post('/auth/email', ['email' => 'Bob@COMPANY.com']), 'https://idp.company.com');

        $this->assertSame('Bob@COMPANY.com', $query['login_hint']);

        $this->answer($this->company, $query, ['email' => 'bob@company.com', 'email_verified' => true])->assertRedirect(url('/'));
        $this->assertAuthenticated();
    }

    #[Test]
    public function any_other_email_goes_back_to_the_apps_login_with_the_email_kept(): void
    {
        $this->from('/sign-in')->post('/auth/email', ['email' => 'bob@example.com'])
            ->assertRedirect(url('/sign-in'))
            ->assertSessionHasInput('email', 'bob@example.com');
    }

    /** OIDC_DOMAINS, the README's env table: the default provider's domains, comma-separated. */
    #[Test]
    public function oidc_domains_sends_each_domain_it_lists_to_the_default_provider(): void
    {
        $config = __DIR__.'/../../config/lanyard-connect.php';
        $_SERVER['OIDC_DOMAINS'] = ' company.com, eu.company.com ,,';

        try {
            $domains = (require $config)['domains'];
        } finally {
            unset($_SERVER['OIDC_DOMAINS']);
        }

        $this->assertSame(['company.com' => 'default', 'eu.company.com' => 'default'], $domains);
        $this->assertSame([], (require $config)['domains']);
    }

    #[Test]
    public function the_password_login_refuses_a_user_at_an_sso_domain(): void
    {
        User::query()->create(['email' => 'bob@company.com', 'password' => Hash::make('bobs-password')]);
        $alice = User::query()->create(['email' => 'alice@example.com', 'password' => Hash::make('alices-password')]);

        $this->post('/login', ['email' => 'bob@company.com', 'password' => 'bobs-password'])
            ->assertSessionHasErrors(['email' => 'company.com accounts sign in with single sign-on.']);
        $this->assertGuest();

        $this->post('/login', ['email' => 'alice@example.com', 'password' => 'alices-password'])->assertRedirect(url('/'));
        $this->assertAuthenticatedAs($alice);
    }

    #[Test]
    public function a_domain_claimed_by_another_provider_signs_nobody_in(): void
    {
        // A passwordless user the other provider's verified email would link to, were it not company.com's.
        User::query()->create(['email' => 'bob@company.com']);

        $this->signIn($this->other, ['email' => 'bob@company.com', 'email_verified' => true])
            ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');

        $this->assertGuest();
        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    #[Test]
    public function a_domain_claimed_by_another_provider_links_to_nobody(): void
    {
        $alice = User::query()->create(['email' => 'alice@example.com', 'password' => Hash::make('alices-password')]);
        $query = $this->authorizeQuery($this->actingAs($alice)->post('/auth/link/other'), 'https://other.example');

        $this->answer($this->other, $query, ['email' => 'bob@company.com', 'email_verified' => true])
            ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');

        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    /**
     * The provider an email-first sign in went to has to vouch for the
     * domain: say, a provider that signs in people of many domains.
     *
     * @param  array<string, mixed>  $claims  the sign in's
     */
    #[Test]
    #[DataProvider('emailsTheProviderDidNotVouchFor')]
    public function an_email_first_sign_in_comes_back_with_a_verified_email_at_the_domain_or_signs_nobody_in(array $claims): void
    {
        $query = $this->authorizeQuery($this->post('/auth/email', ['email' => 'bob@company.com']), 'https://idp.company.com');
        $this->company->userinfo = [];

        $this->answer($this->company, $query, $claims)
            ->assertSessionHas('error', 'Sign in failed: The identity provider did not confirm an email address at company.com.');

        $this->assertGuest();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function emailsTheProviderDidNotVouchFor(): array
    {
        return [
            'another domain' => [['email' => 'bob@gmail.com', 'email_verified' => true]],
            'unverified' => [['email' => 'bob@company.com', 'email_verified' => false]],
            'no email' => [[]],
        ];
    }

    /**
     * A domain is matched as mail reaches it, configured or in an email:
     * NFKC, then IDNA UTS #46 to ASCII, lower case, no trailing dot. A
     * look-alike that doesn't normalise to it is another domain, and so is
     * a subdomain.
     */
    #[Test]
    #[DataProvider('spellingsOfADomain')]
    public function a_domain_matches_in_every_spelling_of_it_and_a_look_alike_is_another_domain(string $configured, string $email, ?string $provider): void
    {
        config(['lanyard-connect.domains' => [$configured => 'company']]);

        $this->assertSame($provider, $this->app->make(SsoDomains::class)->providerFor($email));
    }

    /** @return array<string, array{string, string, string|null}> */
    public static function spellingsOfADomain(): array
    {
        return [
            'case' => ['Company.com', 'bob@COMPANY.COM', 'company'],
            'fullwidth, which NFKC folds' => ['company.com', "bob@\u{FF43}\u{FF4F}\u{FF4D}\u{FF50}\u{FF41}\u{FF4E}\u{FF59}\u{FF0E}com", 'company'],
            'an IDN configured in Unicode, the email in punycode' => ['bücher.example', 'bob@xn--bcher-kva.example', 'company'],
            'an IDN configured in punycode, the email in Unicode' => ['xn--bcher-kva.example', 'bob@BÜCHER.example', 'company'],
            'a trailing dot in the email' => ['company.com', 'bob@company.com.', 'company'],
            'a trailing dot in the configuration' => ['company.com.', 'bob@company.com', 'company'],
            'a homoglyph, Cyrillic es for c' => ['company.com', "bob@\u{0441}ompany.com", null],
            'a subdomain' => ['company.com', 'bob@eu.company.com', null],
        ];
    }

    /**
     * Another provider's identity linked to a user at company.com (before
     * the domain was configured, say) signs them in no more: their stored
     * email decides, and the token carries none.
     */
    #[Test]
    public function a_user_at_an_sso_domain_is_signed_in_by_no_other_provider_whose_token_has_no_email(): void
    {
        $this->linkToOther(User::query()->create(['email' => 'bob@company.com']));
        $this->other->userinfo = [];

        $this->signIn($this->other)
            ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');

        $this->assertGuest();
    }

    /** The same, when the token carries an email at another domain. */
    #[Test]
    public function a_user_at_an_sso_domain_is_signed_in_by_no_other_provider_whose_token_has_another_email(): void
    {
        $this->linkToOther(User::query()->create(['email' => 'bob@company.com']));

        $this->signIn($this->other, ['email' => 'bob@gmail.com', 'email_verified' => true])
            ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');

        $this->assertGuest();
    }

    /** A user at company.com connects no other provider: it would sign them in, now and later. */
    #[Test]
    public function a_user_at_an_sso_domain_links_no_other_provider(): void
    {
        $bob = User::query()->create(['email' => 'bob@company.com']);
        $query = $this->authorizeQuery($this->actingAs($bob)->post('/auth/link/other'), 'https://other.example');

        $this->answer($this->other, $query, ['email' => 'bob@gmail.com', 'email_verified' => true])
            ->assertSessionHas('error', 'Sign in failed: company.com accounts sign in through their own identity provider.');

        $this->assertSame(0, DB::table('sso_identities')->count());
    }

    /** The other provider's subject linked to the user, as an earlier link left it. */
    private function linkToOther(User $user): void
    {
        DB::table('sso_identities')->insert([
            'issuer' => 'https://other.example',
            'sub' => $this->other->sub,
            'user_id' => (string) $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
