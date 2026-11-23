<?php

namespace Lanyard\SecurityEvents;

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\Security\Secrets;
use SensitiveParameter;

/**
 * The SSF streams CAEP events go out on (handoff 4, assumed choice 36): one
 * per client, made by an operator (lanyard:client-settings --ssf-push,
 * --ssf-poll), which delivers every event Lanyard sends, or by the client
 * through the management API, which delivers what it requested. A public
 * client has none: it has no client credentials to manage or poll one with.
 * Back-channel logout carries on beside a stream.
 */
final readonly class Streams
{
    public const string SESSION_REVOKED = 'https://schemas.openid.net/secevent/caep/event-type/session-revoked';

    public const string CREDENTIAL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/credential-change';

    public const string ASSURANCE_LEVEL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/assurance-level-change';

    /** The events Lanyard sends (events_supported). */
    public const array EVENTS = [self::SESSION_REVOKED, self::CREDENTIAL_CHANGE, self::ASSURANCE_LEVEL_CHANGE];

    /** The scopes of the management API, each given to a client only when registered with it. */
    public const array SCOPES = [
        'ssf.read' => 'Read its security event stream',
        'ssf.manage' => 'Set up and remove its security event stream',
    ];

    public function __construct(
        private Factory $validation,
        private ClientRegistrations $registrations,
        private Secrets $secrets,
        private DatabaseManager $db,
        private SsfDeliveries $deliveries,
    ) {}

    public function of(Client $client): ?Stream
    {
        return Stream::query()->where('client_id', $client->id)->first();
    }

    /**
     * The stream a client asks for through the management API (SSF 1.0
     * section 8.1.1.1): pushed to its endpoint, with the authorization
     * header it gives, or polled, delivering those of the events it
     * requested that Lanyard sends (events_delivered, a subset of both: SSF
     * 1.0 section 8.1.1). Null when it has one already.
     *
     * @param  list<string>  $eventsRequested
     *
     * @throws ValidationException
     */
    public function create(Client $client, string $deliveryMethod, ?string $endpointUrl, #[SensitiveParameter] ?string $authorizationHeader, array $eventsRequested): ?Stream
    {
        $this->check($client, $deliveryMethod, $endpointUrl);

        // The unique client_id decides, so two creates at once make one
        // stream. In a savepoint inside a caller's transaction, which
        // PostgreSQL would otherwise abort.
        try {
            return $this->db->transaction(fn () => $this->save(new Stream, $client, $deliveryMethod, $endpointUrl, $authorizationHeader, array_values(array_unique($eventsRequested)), Stream::RECEIVER));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * An operator's stream for the client, delivering every event Lanyard
     * sends: made, or the client's stream replaced under its ID, keeping
     * its subject format and status.
     *
     * @throws ValidationException
     */
    public function setByOperator(Client $client, string $deliveryMethod, ?string $endpointUrl): Stream
    {
        $this->check($client, $deliveryMethod, $endpointUrl);

        return $this->save($this->of($client) ?? new Stream, $client, $deliveryMethod, $endpointUrl, null, self::EVENTS, Stream::OPERATOR);
    }

    /**
     * How the client's stream names people in its SETs: complex (person and
     * session) or iss_sub (the person only).
     *
     * @throws ValidationException
     */
    public function setSubjectFormat(Client $client, string $subjectFormat): void
    {
        $this->checkMayHaveOne($client);
        $this->validation->make(['subject_format' => $subjectFormat], ['subject_format' => [Rule::in([Stream::COMPLEX, Stream::ISS_SUB])]], [
            'subject_format' => 'The subject format (subject_format) is complex (the person and the session) or iss_sub (the person only).',
        ])->validate();

        $stream = $this->of($client) ?? throw ValidationException::withMessages(['subject_format' => 'There is no stream to set the subject format (subject_format) of.']);
        $stream->forceFill(['subject_format' => $subjectFormat])->save();
    }

    /** The client's stream goes, and the SETs it was still owed are cancelled. */
    public function remove(Client $client): void
    {
        $this->db->transaction(function () use ($client) {
            Stream::query()->where('client_id', $client->id)->delete();
            $this->deliveries->cancelOwedTo($client->id);
        });
    }

    /** @throws ValidationException for a public client */
    public function checkMayHaveOne(Client $client): void
    {
        if (! $client->confidential()) {
            throw ValidationException::withMessages(['stream' => "\"{$client->name}\" is a public client, so it can't have a stream: it has no client credentials to manage or poll one with."]);
        }
    }

    /** @throws ValidationException */
    private function check(Client $client, string $deliveryMethod, ?string $endpointUrl): void
    {
        $this->checkMayHaveOne($client);
        $this->validation->make(['delivery_method' => $deliveryMethod], ['delivery_method' => [Rule::in([Stream::PUSH, Stream::POLL])]], [
            'delivery_method' => 'The delivery method (delivery_method) is '.Stream::PUSH.' (push) or '.Stream::POLL.' (poll).',
        ])->validate();

        if ($deliveryMethod === Stream::PUSH) {
            $this->registrations->checkEndpointUrl((string) $endpointUrl);
        }
    }

    /** @param  list<string>  $events */
    private function save(Stream $stream, Client $client, string $deliveryMethod, ?string $endpointUrl, #[SensitiveParameter] ?string $authorizationHeader, array $events, string $createdBy): Stream
    {
        $push = $deliveryMethod === Stream::PUSH;

        $stream->forceFill([
            'id' => $stream->exists ? $stream->id : (string) Str::uuid(),
            'client_id' => $client->id,
            'delivery_method' => $deliveryMethod,
            'endpoint_url' => $push ? $endpointUrl : null,
            'authorization_header' => $push && $authorizationHeader !== null ? $this->secrets->encrypt(Secrets::STREAM_AUTHORIZATION, $authorizationHeader) : null,
            'events_requested' => $events,
            'events_delivered' => array_values(array_intersect(self::EVENTS, $events)),
            'created_by' => $createdBy,
        ])->save();

        return $stream;
    }
}
