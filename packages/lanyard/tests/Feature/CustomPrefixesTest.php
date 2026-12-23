<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lanyard\Signing\SigningKeys;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * A host that puts Lanyard's paths and tables under prefixes of its own, with
 * an issuer that has a path. Migrated afresh before and after, since the
 * table prefix is fixed once migrated.
 */
#[ResetRefreshDatabaseState]
final class CustomPrefixesTest extends TestCase
{
    private const array TABLES = ['access_requests', 'access_tokens', 'auth_codes', 'client_assignments', 'client_claim_groups', 'clients', 'grants',
        'group_members', 'groups', 'received_signals', 'refresh_tokens', 'security_events', 'session_clients', 'sessions', 'signal_senders', 'signing_keys', 'subjects', 'event_deliveries', 'streams',
        'client_resources', 'consents', 'audit_events', 'admin_roles', 'access_reviews', 'access_review_items'];

    public function test_the_endpoints_live_under_the_configured_prefix_with_lanyard_names_and_discovery_under_the_issuer(): void
    {
        app(SigningKeys::class)->rotate();

        $this->getJson('/tenant/.well-known/openid-configuration')->assertOk()->assertJson([
            'issuer' => 'https://idp.example/tenant',
            'authorization_endpoint' => 'https://idp.example/sso/authorize',
            'token_endpoint' => 'https://idp.example/sso/token',
            'userinfo_endpoint' => 'https://idp.example/sso/userinfo',
            'jwks_uri' => 'https://idp.example/sso/jwks',
            'end_session_endpoint' => 'https://idp.example/sso/logout',
            'revocation_endpoint' => 'https://idp.example/sso/revoke',
            'acr_values_supported' => ['low', 'high'],
        ]);
        $this->getJson('/sso/jwks')->assertOk();

        $names = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->getName())->filter()->values();
        $this->assertEqualsCanonicalizing(
            ['lanyard.discovery', 'lanyard.jwks', 'lanyard.token', 'lanyard.userinfo', 'lanyard.authorize', 'lanyard.logout', 'lanyard.logout.confirm', 'lanyard.access-requests', 'lanyard.revoke', 'lanyard.signals',
                'lanyard.ssf-configuration', 'lanyard.ssf.stream.read', 'lanyard.ssf.stream.create', 'lanyard.ssf.stream.delete', 'lanyard.ssf.status', 'lanyard.ssf.verify', 'lanyard.ssf.poll',
                'lanyard.oauth-authorization-server', 'lanyard.introspect', 'lanyard.consent', 'lanyard.agents.revoke'],
            $names->filter(fn (string $name) => str_starts_with($name, 'lanyard.'))->all(),
        );
        $this->assertSame('/sso/access-requests', route('lanyard.access-requests', absolute: false));
    }

    /** Between host and issuer path (SSF 1.0 section 7.2), unlike discovery, which follows the issuer's path. */
    public function test_the_ssf_configuration_lives_at_the_well_known_segment_inserted_before_the_issuers_path(): void
    {
        $this->getJson('/.well-known/ssf-configuration/tenant')->assertOk()->assertJson([
            'issuer' => 'https://idp.example/tenant',
            'jwks_uri' => 'https://idp.example/sso/jwks',
            'configuration_endpoint' => 'https://idp.example/sso/ssf/stream',
            'status_endpoint' => 'https://idp.example/sso/ssf/status',
            'verification_endpoint' => 'https://idp.example/sso/ssf/verify',
        ]);

        $this->getJson('/tenant/.well-known/ssf-configuration')->assertNotFound();
        $this->getJson('/.well-known/ssf-configuration')->assertNotFound();
    }

    public function test_every_table_and_index_carries_the_configured_prefix(): void
    {
        $tables = collect(Schema::getTableListing(schemaQualified: false));

        $this->assertEqualsCanonicalizing(array_map(fn (string $table) => "acme_{$table}", self::TABLES), $tables->filter(fn (string $table) => str_starts_with($table, 'acme_'))->all());
        $this->assertSame([], $tables->filter(fn (string $table) => str_starts_with($table, 'lanyard_'))->all());

        foreach (self::TABLES as $table) {
            foreach (Schema::getIndexes("acme_{$table}") as $index) {
                $this->assertTrue($index['primary'] || str_starts_with($index['name'], 'acme_'), "Index {$index['name']} on acme_{$table} isn't prefixed.");
            }
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'lanyard.issuer' => 'https://idp.example/tenant',
            'lanyard.routes.prefix' => 'sso',
            'lanyard.table_prefix' => 'acme_',
        ]);
    }
}
