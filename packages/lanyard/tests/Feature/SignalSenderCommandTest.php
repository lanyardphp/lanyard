<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Models\Client;
use Lanyard\Models\SignalSender;
use Lanyard\Signals\Effects;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * lanyard:signal-sender adds (or updates), updates, removes and lists who
 * may send the IdP security events, through Lanyard\Signals\Senders, and prints
 * what each event type it may send does (Lanyard\Signals\Effects).
 */
final class SignalSenderCommandTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string VENDOR = 'https://vendor.example';

    public function test_add_registers_a_vendor_sender_and_running_it_again_changes_nothing(): void
    {
        $add = ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks', '--event' => [Effects::CREDENTIAL_COMPROMISE, Effects::VERIFICATION, 'https://vendor.example/event/other'], '--email-subjects' => true];
        $expected = [0, [
            'INFO  Signal sender "https://vendor.example" is ready.',
            'Keys: https://vendor.example/jwks',
            'Names people by: their email address',
            'May send:',
            Effects::CREDENTIAL_COMPROMISE.': signs the person out everywhere: their host sessions, IdP sessions and tokens',
            Effects::VERIFICATION.': acknowledged: it checks the stream, and touches nobody',
            'https://vendor.example/event/other: accepted, with no effect',
        ]];

        $this->assertSame($expected, $this->runCommand('lanyard:signal-sender', $add));
        $this->assertSame($expected, $this->runCommand('lanyard:signal-sender', $add));

        $sender = SignalSender::query()->sole();
        $this->assertSame([self::VENDOR, 'https://vendor.example/jwks', null, null, true], [$sender->issuer, $sender->jwks_uri, $sender->jwks, $sender->client_id, $sender->email_subjects]);
        $this->assertSame([Effects::CREDENTIAL_COMPROMISE, Effects::VERIFICATION, 'https://vendor.example/event/other'], $sender->event_types);
    }

    public function test_a_new_sender_sends_no_event_types_and_names_nobody_until_told(): void
    {
        $this->assertSame([0, [
            'INFO  Signal sender "https://vendor.example" is ready.',
            'Keys: https://vendor.example/jwks',
            'Names people by: nobody (a vendor names people by email only with --email-subjects)',
            'May send no event types yet (--event).',
        ]], $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks']));
    }

    public function test_an_app_sender_with_inline_keys_names_people_by_their_sub_at_its_client_and_is_warned_about_session_revoked(): void
    {
        $app = $this->registerApp('app');

        [$exitCode, $lines] = $this->runCommand('lanyard:signal-sender', [
            'action' => 'add', 'issuer' => 'https://app.example', '--jwks' => self::jwks(), '--client' => $app->id, '--event' => [Effects::SESSION_REVOKED],
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame([
            'INFO  Signal sender "https://app.example" is ready.',
            'Keys: inline',
            'Names people by: their sub at "app" (iss_sub)',
            'May send:',
            Effects::SESSION_REVOKED.': signs the person out everywhere: their host sessions, IdP sessions and tokens',
            'WARN  Many apps send session-revoked whenever someone signs out of them: each sign out at "app" then signs that person out everywhere.',
        ], $lines);
        $this->assertSame($app->id, SignalSender::query()->sole()->client_id);
        $this->assertSame(json_decode(self::jwks(), true), json_decode((string) SignalSender::query()->sole()->jwks, true));
    }

    public function test_the_client_an_app_sender_is_bound_to_is_named_as_data(): void
    {
        $app = $this->registerApp('app');
        $app->forceFill(['name' => "<fg=red>app</>\e]0;x\x07"])->save();
        $shown = '"<fg=red>app</>\u{001B}]0;x\u{0007}"';

        [, $lines] = $this->runCommand('lanyard:signal-sender', [
            'action' => 'add', 'issuer' => 'https://app.example', '--jwks' => self::jwks(), '--client' => $app->id, '--event' => [Effects::SESSION_REVOKED],
        ]);

        $this->assertContains("Names people by: their sub at {$shown} (iss_sub)", $lines);
        $this->assertContains("WARN  Many apps send session-revoked whenever someone signs out of them: each sign out at {$shown} then signs that person out everywhere.", $lines);
        $this->assertStringContainsString("their sub at {$shown} (iss_sub)", implode("\n", $this->runCommand('lanyard:signal-sender', ['action' => 'list'])[1]));
    }

    public function test_update_changes_only_what_it_is_given_and_keys_given_one_way_replace_the_other(): void
    {
        $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks', '--event' => [Effects::ACCOUNT_DISABLED], '--email-subjects' => true]);

        $this->assertSame(0, $this->runCommand('lanyard:signal-sender', ['action' => 'update', 'issuer' => self::VENDOR, '--jwks' => self::jwks()])[0]);
        $sender = SignalSender::query()->sole();
        $this->assertSame([null, [Effects::ACCOUNT_DISABLED], true], [$sender->jwks_uri, $sender->event_types, $sender->email_subjects]);
        $this->assertNotNull($sender->jwks);

        $this->runCommand('lanyard:signal-sender', ['action' => 'update', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/keys', '--event' => ['none'], '--no-email-subjects' => true]);
        $sender->refresh();
        $this->assertSame(['https://vendor.example/keys', null, [], false], [$sender->jwks_uri, $sender->jwks, $sender->event_types, $sender->email_subjects]);
    }

    public function test_update_binds_a_sender_to_a_client_and_none_unbinds_it(): void
    {
        $app = $this->registerApp('app');
        $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks']);

        $this->runCommand('lanyard:signal-sender', ['action' => 'update', 'issuer' => self::VENDOR, '--client' => $app->id]);
        $this->assertSame($app->id, SignalSender::query()->sole()->client_id);

        $this->runCommand('lanyard:signal-sender', ['action' => 'update', 'issuer' => self::VENDOR, '--client' => 'none']);
        $this->assertNull(SignalSender::query()->sole()->client_id);
    }

    public function test_update_and_remove_refuse_a_sender_that_isnt_there(): void
    {
        $this->assertSame([1, ['ERROR  No signal sender has the issuer "https://vendor.example" (issuer).']], $this->runCommand('lanyard:signal-sender', ['action' => 'update', 'issuer' => self::VENDOR, '--event' => [Effects::VERIFICATION]]));
        $this->assertSame([1, ['ERROR  No signal sender has the issuer "https://vendor.example" (issuer).']], $this->runCommand('lanyard:signal-sender', ['action' => 'remove', 'issuer' => self::VENDOR]));
        $this->assertFalse(SignalSender::query()->exists());
    }

    public function test_remove_takes_the_sender_and_running_it_again_is_refused(): void
    {
        $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks']);

        $this->assertSame([0, ['INFO  Signal sender "https://vendor.example" is removed: its SETs are refused from now on.']], $this->runCommand('lanyard:signal-sender', ['action' => 'remove', 'issuer' => self::VENDOR]));
        $this->assertFalse(SignalSender::query()->exists());
        $this->assertSame(1, $this->runCommand('lanyard:signal-sender', ['action' => 'remove', 'issuer' => self::VENDOR])[0]);
    }

    public function test_list_shows_each_sender_by_issuer(): void
    {
        $this->assertSame([0, ['INFO  There are no signal senders yet: every SET is refused.']], $this->runCommand('lanyard:signal-sender', ['action' => 'list']));

        $app = $this->registerApp('app');
        $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks', '--email-subjects' => true]);
        $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => 'https://app.example', '--jwks' => self::jwks(), '--client' => $app->id, '--event' => [Effects::CREDENTIAL_COMPROMISE, Effects::VERIFICATION]]);

        [$exitCode, $lines] = $this->runCommand('lanyard:signal-sender', ['action' => 'list']);

        $this->assertSame(0, $exitCode);
        $rows = array_values(array_filter($lines, fn (string $line) => str_starts_with($line, '|')));
        $this->assertSame(['Issuer', 'Keys', 'Names people by', 'Event types'], self::cells($rows[0]));
        $this->assertSame(['https://app.example', 'inline', 'their sub at "app" (iss_sub)', Effects::CREDENTIAL_COMPROMISE], self::cells($rows[1]));
        $this->assertSame(['', '', '', Effects::VERIFICATION], self::cells($rows[2]));
        $this->assertSame([self::VENDOR, 'https://vendor.example/jwks', 'their email address', 'none'], self::cells($rows[3]));
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_a_sender_it_cant_take_is_refused_and_nothing_is_stored(array $options, array $errors): void
    {
        $this->registerApp('app');
        $this->registerApp('revoked')->forceFill(['revoked' => true])->save();
        $ids = ['{app}' => (string) Client::query()->where('name', 'app')->value('id'), '{revoked}' => (string) Client::query()->where('name', 'revoked')->value('id')];
        $options = array_map(fn (mixed $value) => is_string($value) ? strtr($value, $ids) : $value, $options);

        $this->assertSame([1, array_map(fn (string $error) => 'ERROR  '.strtr($error, $ids), $errors)], $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, ...$options]));
        $this->assertFalse(SignalSender::query()->exists());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function refusals(): iterable
    {
        yield 'no keys' => [[], ['Give the keys of signal sender "https://vendor.example": a JWKS URI (--jwks-uri) or an inline JWKS (--jwks).']];
        yield 'keys both ways' => [['--jwks-uri' => 'https://vendor.example/jwks', '--jwks' => self::jwks()], ['Give a sender\'s keys one way: at a URI (--jwks-uri) or inline (--jwks).']];
        yield 'not a URL' => [['--jwks-uri' => 'vendor.example/jwks'], ['A sender\'s JWKS URI (--jwks-uri) is an https URL of at most 2048 characters.']];
        yield 'not JSON' => [['--jwks' => 'keys'], ['The inline JWKS (--jwks) can\'t be used: A JWKS is a JSON object with a "keys" array (RFC 7517 section 5).']];
        yield 'a symmetric key' => [['--jwks' => '{"keys":[{"kty":"oct","k":"c2VjcmV0"}]}'], ['The inline JWKS (--jwks) can\'t be used: The JWKS holds a secret: a symmetric (oct) key or a private key. A sender signs with its private key and publishes only the public half; one it has shared should be replaced.']];
        yield 'a private key' => [['--jwks' => (string) json_encode(['keys' => [[...json_decode(self::jwks(), true)['keys'][0], 'd' => 'c2VjcmV0']]])], ['The inline JWKS (--jwks) can\'t be used: The JWKS holds a secret: a symmetric (oct) key or a private key. A sender signs with its private key and publishes only the public half; one it has shared should be replaced.']];
        yield 'no usable key' => [['--jwks' => '{"keys":[{"kty":"OKP","crv":"Ed25519","x":"AAAA"}]}'], ['The inline JWKS (--jwks) holds no key Lanyard verifies SETs with: an RSA key (RS256) or an EC P-256 key (ES256).']];
        yield 'an unknown client' => [['--jwks-uri' => 'https://vendor.example/jwks', '--client' => 'nobody'], ['There is no client "nobody" that isn\'t revoked (--client).']];
        yield 'a revoked client' => [['--jwks-uri' => 'https://vendor.example/jwks', '--client' => '{revoked}'], ['There is no client "{revoked}" that isn\'t revoked (--client).']];
        yield 'email subjects for an app sender' => [['--jwks-uri' => 'https://vendor.example/jwks', '--client' => '{app}', '--email-subjects' => true], ['An app sender, bound to a client (--client), names people by their sub at that client; only a security vendor\'s may name them by email (--email-subjects).']];
        yield 'email subjects both ways' => [['--jwks-uri' => 'https://vendor.example/jwks', '--email-subjects' => true, '--no-email-subjects' => true], ['Give --email-subjects or --no-email-subjects, not both.']];
        yield 'an event type twice' => [['--jwks-uri' => 'https://vendor.example/jwks', '--event' => [Effects::VERIFICATION, Effects::VERIFICATION]], ['Each event type (--event) is named once, by its URI of at most 255 characters.', 'Each event type (--event) is named once, by its URI of at most 255 characters.']];
    }

    public function test_outside_local_and_testing_a_jwks_uri_has_to_be_https(): void
    {
        $this->app?->detectEnvironment(fn () => 'production');

        $this->assertSame([1, ['ERROR  A sender\'s JWKS URI (--jwks-uri) is an https URL of at most 2048 characters.']], $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'http://vendor.example/jwks']));
        $this->assertSame(0, $this->runCommand('lanyard:signal-sender', ['action' => 'add', 'issuer' => self::VENDOR, '--jwks-uri' => 'https://vendor.example/jwks'])[0]);
    }

    /** @return list<string> a table row's cells, trimmed */
    private static function cells(string $row): array
    {
        return array_map(trim(...), array_slice(explode('|', $row), 1, -1));
    }

    /** A JWKS with one RSA public key. */
    private static function jwks(): string
    {
        static $jwks = null;

        if ($jwks === null) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            $jwks = is_array($details) ? (string) json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'n' => Base64Url::encode($details['rsa']['n']), 'e' => Base64Url::encode($details['rsa']['e'])]]]) : '';
        }

        return $jwks;
    }
}
