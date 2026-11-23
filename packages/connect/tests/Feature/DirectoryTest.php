<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\Directory;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class DirectoryTest extends TestCase
{
    #[Test]
    public function it_looks_people_up_in_a_lanyard_providers_directory_as_the_client(): void
    {
        new FakeIdp(config: ['profile' => 'lanyard', 'directory' => ['path' => '/api/people', 'cache_ttl' => 60]]);
        Http::fake(['https://idp.example/api/people/users*' => Http::response(['data' => [['sub' => 'sub-bob', 'name' => 'Bob', 'email' => 'bob@example.com']]])]);

        $people = app(Directory::class)->people(['sub-bob', 'sub-alice', 'sub-bob']);
        app(Directory::class)->people(['sub-alice', 'sub-bob']);

        $this->assertSame(['sub-bob' => ['sub' => 'sub-bob', 'name' => 'Bob', 'email' => 'bob@example.com']], $people);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://idp.example/api/people/users?sub%5B0%5D=sub-alice&sub%5B1%5D=sub-bob'
            && $request->hasHeader('Authorization', 'Bearer client-token-1'));
    }

    #[Test]
    public function the_directory_is_lanyards_and_a_standard_provider_has_none(): void
    {
        new FakeIdp;

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage("The directory is a Lanyard API, and the provider [default] uses the standard profile. If it is a Lanyard IdP, set 'providers.default.profile' to lanyard in config/lanyard-connect.php.");

        app(Directory::class);
    }
}
