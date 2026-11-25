<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;

/**
 * An operator's stream, set with lanyard:client-settings: --ssf-push or
 * --ssf-poll make one delivering every CAEP event Lanyard sends, replacing any
 * the client made; --ssf-subjects changes how it names people; --ssf=none
 * removes it. Back-channel logout carries on beside it, and a public client
 * gets none of it.
 */
final class StreamSettingsCommandTest extends TestCase
{
    use RunsCommands;

    private const string ID = '019a9a00-0000-7000-8000-00000000000a';

    private const string EVERYONE = 'INFO  Everyone may use "app".';

    private const string PUSH = 'https://app.example/ssf/events';

    private const string PUSHED = '"app" is pushed security events at '.self::PUSH.', naming people by complex subjects.';

    private const string NO_STREAM = '"app" has no security event stream.';

    public function test_ssf_push_sets_up_an_operators_stream_with_every_event_beside_back_channel_logout(): void
    {
        $client = $this->register();

        $this->assertSame([0, [self::EVERYONE, self::PUSHED]], $this->settings(['--ssf-push' => self::PUSH]));

        $stream = $this->stream();
        $this->assertSame(
            [Stream::PUSH, self::PUSH, null, Streams::EVENTS, Streams::EVENTS, Stream::COMPLEX, Stream::ENABLED, Stream::OPERATOR],
            [$stream->delivery_method, $stream->endpoint_url, $stream->authorization_header, $stream->events_requested, $stream->events_delivered, $stream->subject_format, $stream->status, $stream->created_by],
        );
        $this->assertSame('https://app.example/backchannel', $client->refresh()->backchannel_logout_uri);
    }

    public function test_the_options_change_the_stream_under_its_id_leaving_it_out_keeps_it_and_none_removes_it(): void
    {
        $this->register();
        $this->settings(['--ssf-push' => self::PUSH]);
        $id = $this->stream()->id;

        $this->assertSame([0, [self::EVERYONE, '"app" is pushed security events at '.self::PUSH.', naming people by iss_sub subjects.']], $this->settings(['--ssf-subjects' => 'iss_sub']));
        $this->assertSame([$id, Stream::PUSH, Stream::ISS_SUB], [$this->stream()->id, $this->stream()->delivery_method, $this->stream()->subject_format]);

        $this->assertSame([0, [self::EVERYONE, '"app" polls for security events, naming people by iss_sub subjects.']], $this->settings(['--ssf-poll' => true]));
        $this->assertSame([$id, Stream::POLL, null, Stream::ISS_SUB], [$this->stream()->id, $this->stream()->delivery_method, $this->stream()->endpoint_url, $this->stream()->subject_format]);

        $this->assertSame([0, [self::EVERYONE, '"app" is pushed security events at https://app.example/other, naming people by complex subjects.']], $this->settings(['--ssf-push' => 'https://app.example/other', '--ssf-subjects' => 'complex']));
        $this->assertSame([$id, 'https://app.example/other', Stream::COMPLEX], [$this->stream()->id, $this->stream()->endpoint_url, $this->stream()->subject_format]);

        $this->assertSame([0, [self::EVERYONE]], $this->settings([]));
        $this->assertSame([$id, 'https://app.example/other'], [$this->stream()->id, $this->stream()->endpoint_url]);

        $this->assertSame([0, [self::EVERYONE, self::NO_STREAM]], $this->settings(['--ssf' => 'none']));
        $this->assertSame(0, Stream::query()->count());

        $this->assertSame([0, [self::EVERYONE, self::NO_STREAM]], $this->settings(['--ssf' => 'none']));
    }

    public function test_an_operators_stream_replaces_the_one_the_client_made_under_its_id(): void
    {
        $client = $this->register();
        $made = app(Streams::class)->create($client, Stream::PUSH, 'https://app.example/its-own', 'Bearer its-own', [Streams::SESSION_REVOKED]);
        app(Streams::class)->setSubjectFormat($client, Stream::ISS_SUB);
        $this->assertNotNull($made);

        $this->assertSame([0, [self::EVERYONE, '"app" is pushed security events at '.self::PUSH.', naming people by iss_sub subjects.']], $this->settings(['--ssf-push' => self::PUSH]));

        $stream = $this->stream();
        $this->assertSame(
            [$made->id, self::PUSH, null, Streams::EVENTS, Streams::EVENTS, Stream::ISS_SUB, Stream::OPERATOR],
            [$stream->id, $stream->endpoint_url, $stream->authorization_header, $stream->events_requested, $stream->events_delivered, $stream->subject_format, $stream->created_by],
        );
    }

    public function test_a_refused_option_names_itself_and_changes_nothing(): void
    {
        $client = $this->register();

        foreach ([
            'an http push URL outside local' => [['--ssf-push' => 'http://app.example/ssf/events'], 'production', 'ERROR  The push endpoint (--ssf-push) field must be an https URL.'],
            'a push URL on a special-use address outside local' => [['--ssf-push' => 'https://10.0.0.7/ssf/events'], 'production', 'ERROR  The push endpoint (--ssf-push) field must reach a public address, not a special-use one (loopback, private, link-local and the like).'],
            'a push URL that isn\'t one' => [['--ssf-push' => 'app.example/ssf'], 'testing', 'ERROR  The push endpoint (--ssf-push) field must be a valid URL.'],
            'subjects of no format' => [['--ssf-poll' => true, '--ssf-subjects' => 'email'], 'testing', 'ERROR  The subject format (--ssf-subjects) is complex (the person and the session) or iss_sub (the person only).'],
            'subjects without a stream' => [['--ssf-subjects' => 'iss_sub'], 'testing', 'ERROR  There is no stream to set the subject format (--ssf-subjects) of.'],
            '--ssf other than none' => [['--ssf' => 'poll'], 'testing', 'ERROR  --ssf takes only "none", which removes the client\'s stream; --ssf-push or --ssf-poll sets one up.'],
            'push and poll' => [['--ssf-push' => self::PUSH, '--ssf-poll' => true], 'testing', 'ERROR  Give at most one of --ssf-push, --ssf-poll and --ssf=none, and no --ssf-subjects with --ssf=none.'],
            'poll and none' => [['--ssf-poll' => true, '--ssf' => 'none'], 'testing', 'ERROR  Give at most one of --ssf-push, --ssf-poll and --ssf=none, and no --ssf-subjects with --ssf=none.'],
            'none with subjects' => [['--ssf' => 'none', '--ssf-subjects' => 'iss_sub'], 'testing', 'ERROR  Give at most one of --ssf-push, --ssf-poll and --ssf=none, and no --ssf-subjects with --ssf=none.'],
        ] as $what => [$options, $environment, $error]) {
            $this->app?->detectEnvironment(fn () => $environment);

            $this->assertSame([1, [$error]], $this->settings(['--min-acr' => 'high', ...$options]), $what);
            $this->assertSame([0, null], [Stream::query()->count(), $client->refresh()->min_acr], $what);
        }
    }

    public function test_the_clients_name_is_printed_as_data_even_in_a_refusal(): void
    {
        $client = $this->register();
        $client->forceFill(['name' => "<fg=red>app</>\n"])->save();

        $this->assertContains('"<fg=red>app</>\u{000A}" is pushed security events at '.self::PUSH.', naming people by complex subjects.', $this->settings(['--ssf-push' => self::PUSH])[1]);

        $client->forceFill(['secret' => null])->save();
        $this->assertSame([1, ['ERROR  "<fg=red>app</>\u{000A}" is a public client, so it can\'t have a stream: it has no client credentials to manage or poll one with.']], $this->settings(['--ssf-poll' => true]));
    }

    public function test_a_public_client_gets_no_stream_and_none_of_the_options(): void
    {
        $client = $this->register();
        $client->forceFill(['secret' => null])->save();
        $error = 'ERROR  "app" is a public client, so it can\'t have a stream: it has no client credentials to manage or poll one with.';

        foreach ([['--ssf-push' => self::PUSH], ['--ssf-poll' => true], ['--ssf' => 'none'], ['--ssf-subjects' => 'iss_sub']] as $options) {
            $this->assertSame([1, [$error]], $this->settings($options), (string) array_key_first($options));
        }

        $this->assertSame(0, Stream::query()->count());
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, list<string>}
     */
    private function settings(array $options): array
    {
        return $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, ...$options]);
    }

    private function register(): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            backchannelLogoutUri: 'https://app.example/backchannel',
            id: self::ID,
            access: ClientAccess::Everyone,
        ));
    }

    private function stream(): Stream
    {
        return Stream::query()->where('client_id', self::ID)->sole();
    }
}
