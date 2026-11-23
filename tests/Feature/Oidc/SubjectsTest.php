<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Subjects\Subjects;

/**
 * Subjects: a random value stored per (sector, user), never worked out from
 * anything. The clients of one sector know a person by the same subject; a
 * client without a sector is a sector of its own
 * (OidcProviderTest::test_subjects_are_pairwise_per_client_and_recorded_as_grants).
 */
class SubjectsTest extends OidcTestCase
{
    public function test_clients_in_one_sector_know_a_person_by_the_same_subject()
    {
        $shop = $this->makeClient('Shop', 'http://shop.test', sector: 'example.com');
        $forum = $this->makeClient('Forum', 'http://forum.test', sector: 'example.com');

        $this->signedIn();
        $atShop = $this->verify($this->exchange($this->codeFor($shop), $shop)->json('id_token'));
        $atForum = $this->exchange($this->codeFor($forum), $forum)->json();

        $this->assertSame($atShop['sub'], $this->verify($atForum['id_token'])['sub']);
        $this->assertSame($atShop['sub'], $this->userinfo($atForum['access_token'])->json('sub'));
        $this->assertNotSame($atShop['sid'], $this->verify($atForum['id_token'])['sid']);
        $this->assertSame(1, DB::table('lanyard_subjects')->count());
    }

    public function test_a_subject_is_random_and_stored()
    {
        $sub = $this->subjectIn($this->signedIn()->exchange($this->codeFor()));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $sub, '32 bytes, base64url');
        $this->assertSame($sub, $this->storedSubject($this->client));

        // Nothing it could be worked out from: once it's gone, the same
        // person at the same client is someone new.
        DB::table('lanyard_subjects')->delete();

        $this->assertNotSame($sub, $this->subjectIn($this->exchange($this->codeFor())));
    }

    public function test_two_sign_ins_at_once_make_one_subject()
    {
        $code = $this->signedIn()->codeFor();

        // Another exchange for the same person in the same sector stores
        // its subject just before this one does.
        $stored = false;
        DB::beforeExecuting(function (string $query) use (&$stored) {
            if ($stored || ! preg_match('/^insert\b.*\blanyard_subjects\b/is', $query)) {
                return;
            }

            $stored = true;
            DB::table('lanyard_subjects')->insert([
                'sector' => $this->client->subjectSector(),
                'user_id' => (string) $this->user->id,
                'sub' => 'stored-by-the-exchange-alongside',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $sub = $this->subjectIn($this->exchange($code)->assertOk());

        $this->assertTrue($stored);
        $this->assertSame('stored-by-the-exchange-alongside', $sub);
        $this->assertSame(1, DB::table('lanyard_subjects')->count());
    }

    public function test_deleting_a_user_deletes_their_subjects()
    {
        Http::fake();
        $shop = $this->makeClient('Shop', 'http://shop.test', sector: 'example.com');
        $bob = User::factory()->create();
        $bobsSub = app(Subjects::class)->of($this->client, $bob);

        $this->signedIn();
        $this->exchange($this->codeFor())->assertOk();
        $this->exchange($this->codeFor($shop), $shop)->assertOk();
        $this->assertSame(3, DB::table('lanyard_subjects')->count());

        $this->user->delete();

        $this->assertSame([$bobsSub], DB::table('lanyard_subjects')->pluck('sub')->all());
    }

    private function subjectIn(TestResponse $tokenResponse): string
    {
        return $this->verify($tokenResponse->json('id_token'))['sub'];
    }
}
