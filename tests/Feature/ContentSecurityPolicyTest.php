<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\TestCase;

/**
 * The Inertia shell's CSP (App\Http\Middleware\ContentSecurityPolicy):
 * report-only until the host enforces it, script by origin or nonce alone.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sign_in_page_reports_what_its_policy_would_block()
    {
        $response = $this->get(route('login'))->assertOk();

        $policy = $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertSame(["frame-ancestors 'none'"], $response->headers->all('Content-Security-Policy'), 'Only reported until the host enforces it; DenyFraming\'s own policy is enforced already.');
        $this->assertIsString($policy);

        preg_match("#script-src 'self' 'nonce-([A-Za-z0-9]+)'(;|$)#", $policy, $nonce);
        $this->assertArrayHasKey(1, $nonce, "Script from this origin or with the nonce, and nothing else: {$policy}");
        $this->assertStringContainsString('<script nonce="'.$nonce[1].'">', (string) $response->getContent(), 'The shell\'s inline script carries the nonce.');

        foreach (["default-src 'self'", "style-src 'self' 'unsafe-inline'", "font-src 'self'", "img-src 'self' data:", "connect-src 'self'", "object-src 'none'", "base-uri 'self'"] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }

        $this->assertStringNotContainsString('form-action', $policy, 'Signing in redirects on to a client, which form-action would hold too.');
        $this->assertStringNotContainsString('report-uri', $policy);
    }

    public function test_every_response_gets_a_new_nonce()
    {
        $nonce = fn () => $this->get(route('login'))->headers->get('Content-Security-Policy-Report-Only');

        $this->assertNotSame($nonce(), $nonce());
    }

    public function test_a_host_enforces_it_and_names_where_reports_go()
    {
        config(['app.content_security_policy' => ['enforce' => true, 'report_uri' => 'https://csp-reports.example/']]);

        $response = $this->get(route('password.request'))->assertOk();

        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
        $policies = $response->headers->all('Content-Security-Policy');
        $this->assertCount(2, $policies, 'Next to DenyFraming\'s, which browsers intersect with it.');
        $this->assertContains("frame-ancestors 'none'", $policies);
        $this->assertStringEndsWith('; report-uri https://csp-reports.example/', (string) array_values(array_diff($policies, ["frame-ancestors 'none'"]))[0]);
    }

    /** A report's document-uri is the page's URL: only one that's a route's path alone, which can hold no secret, names where reports go. */
    public function test_only_a_page_without_route_parameters_or_a_query_string_names_the_report_uri()
    {
        config(['app.content_security_policy.report_uri' => 'https://csp-reports.example/', 'keyring.registration.reveal_taken' => true]);
        Route::middleware('web')->get('/a-later-page/{anything}', fn () => Inertia::render('welcome'));
        $user = User::factory()->unverified()->create();
        $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())], absolute: false);

        $this->assertStringContainsString('report-uri https://csp-reports.example/', (string) $this->get(route('login'))->headers->get('Content-Security-Policy-Report-Only'));

        $pages = [
            'a password reset (its token)' => fn () => $this->get(route('password.reset', ['token' => 'a-token', 'email' => 'nora@example.com'])),
            'any signed URL' => fn () => $this->get(route('login', ['signature' => 'a-signature'])),
            'a token in the query string' => fn () => $this->get(route('login', ['token' => 'a-token'])),
            'any query string' => fn () => $this->get(route('login', ['code' => 'a-code'])),
            'a route parameter of any name' => fn () => $this->get('/a-later-page/a-token'),
            'an email verification (its hash, signed; signed in, so last)' => fn () => $this->actingAs($user)->get($verify),
        ];

        foreach ($pages as $page => $visit) {
            $policy = (string) $visit()->assertOk()->headers->get('Content-Security-Policy-Report-Only');
            $this->assertStringContainsString("script-src 'self'", $policy, "{$page} still gets the policy");
            $this->assertStringNotContainsString('report-uri', $policy, "A report's document-uri would carry {$page}'s secret.");
        }
    }

    /** A visit keeps the policy of the page first loaded: one to a page that may send no reports loads it in full, to get its own. */
    public function test_an_inertia_visit_to_a_page_that_sends_no_reports_loads_it_in_full()
    {
        config(['app.content_security_policy.report_uri' => 'https://csp-reports.example/']);
        $reset = route('password.reset', ['token' => 'a-token', 'email' => 'nora@example.com']);

        $this->inertiaVisit($reset)->assertStatus(409)->assertHeader('X-Inertia-Location', $reset);
        $this->inertiaVisit(route('login', ['code' => 'a-code']))->assertStatus(409);
        $this->inertiaVisit(route('login'))->assertOk()->assertHeader('X-Inertia', 'true');

        config(['app.content_security_policy.report_uri' => null]);
        $this->inertiaVisit($reset)->assertOk()->assertHeader('X-Inertia', 'true');
    }

    /** CSP_ENFORCE reads as PHP's booleans do: no and off are false, not a non-empty string that casts to true. */
    public function test_csp_enforce_reads_no_and_off_as_false()
    {
        $saved = getenv('CSP_ENFORCE');

        try {
            foreach (['true' => true, '1' => true, 'yes' => true, 'on' => true, 'false' => false, '0' => false, 'no' => false, 'off' => false, '' => false, 'maybe' => false] as $value => $enforced) {
                putenv("CSP_ENFORCE={$value}");
                $_ENV['CSP_ENFORCE'] = $_SERVER['CSP_ENFORCE'] = (string) $value;

                $this->assertSame($enforced, (require base_path('config/app.php'))['content_security_policy']['enforce'], "CSP_ENFORCE={$value}");
            }
        } finally {
            if ($saved === false) {
                putenv('CSP_ENFORCE');
                unset($_ENV['CSP_ENFORCE'], $_SERVER['CSP_ENFORCE']);
            } else {
                putenv("CSP_ENFORCE={$saved}");
                $_ENV['CSP_ENFORCE'] = $_SERVER['CSP_ENFORCE'] = $saved;
            }
        }
    }

    public function test_the_dev_server_and_an_asset_origin_are_allowed()
    {
        $hot = tempnam(sys_get_temp_dir(), 'hot');
        file_put_contents($hot, 'http://[::1]:5173');
        $this->withVite();
        Vite::useHotFile($hot);
        config(['app.asset_url' => 'https://cdn.example/assets']);

        try {
            $policy = (string) $this->get(route('login'))->assertOk()->headers->get('Content-Security-Policy-Report-Only');
        } finally {
            unlink($hot);
        }

        $this->assertMatchesRegularExpression("#script-src 'self' 'nonce-[A-Za-z0-9]+' http://\[::1\]:5173 https://cdn.example;#", $policy);
        $this->assertStringContainsString("font-src 'self' http://[::1]:5173 https://cdn.example;", $policy);
        $this->assertStringContainsString("connect-src 'self' http://[::1]:5173 ws://[::1]:5173;", $policy);
    }

    public function test_only_the_shell_gets_it()
    {
        $inertiaVisit = $this->inertiaVisit(route('login'))->assertOk();
        $this->assertFalse($inertiaVisit->headers->has('Content-Security-Policy-Report-Only'), 'A later visit\'s JSON is no page.');

        $lanyardPage = $this->get('/oauth/logout?post_logout_redirect_uri=https://evil.test/');
        $this->assertStringContainsString('<meta http-equiv="Content-Security-Policy"', (string) $lanyardPage->getContent());
        $this->assertFalse($lanyardPage->headers->has('Content-Security-Policy-Report-Only'), 'Lanyard\'s pages keep their own policy.');
    }

    /** A later Inertia visit, on the current asset version, so a build in public/ doesn't turn it into a full load. */
    private function inertiaVisit(string $uri): TestResponse
    {
        return $this->get($uri, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
    }
}
