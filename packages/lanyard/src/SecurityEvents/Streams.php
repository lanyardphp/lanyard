<?php

namespace Lanyard\SecurityEvents;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Events\ProviderChanged;
use Lanyard\Exceptions\MayNoLongerManageStream;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\OAuth\LiveToken;
use Lanyard\Security\Secrets;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * The SSF streams CAEP events go out on: one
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

    /** @internal the container builds it */
    public function __construct(
        private Factory $validation,
        private ClientRegistrations $registrations,
        private Secrets $secrets,
        private DatabaseManager $db,
        private SsfDeliveries $deliveries,
        private ClockInterface $clock,
        private Dispatcher $events,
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
     * 1.0 section 8.1.1). Null when it has one already. Made with a token
     * (the API's), it's kept only while that token still lets the client
     * manage one (stillManagedWith()).
     *
     * @param  list<string>  $eventsRequested
     *
     * @throws ValidationException
     * @throws MayNoLongerManageStream when the token no longer lets the client manage a stream
     */
    public function create(Client $client, string $deliveryMethod, ?string $endpointUrl, #[SensitiveParameter] ?string $authorizationHeader, array $eventsRequested, ?AccessToken $madeWith = null): ?Stream
    {
        $this->check($client, $deliveryMethod, $endpointUrl);

        // The unique client_id decides, so two creates at once make one
        // stream. In a savepoint inside a caller's transaction, which
        // PostgreSQL would otherwise abort.
        try {
            return $this->db->transaction(function () use ($client, $deliveryMethod, $endpointUrl, $authorizationHeader, $eventsRequested, $madeWith) {
                $stream = $this->save(new Stream, $client, $deliveryMethod, $endpointUrl, $authorizationHeader, array_values(array_unique($eventsRequested)), Stream::RECEIVER);

                if ($madeWith !== null) {
                    $this->stillManagedWith($madeWith);
                }

                return $stream;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * An operator's stream for the client, delivering every event Lanyard
     * sends: made, or the client's stream replaced under its ID, keeping
     * its subject format and status.
     *
     * @param  string|null  $actorId  who set it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException
     */
    public function setByOperator(Client $client, string $deliveryMethod, ?string $endpointUrl, ?string $actorId = null): Stream
    {
        $this->check($client, $deliveryMethod, $endpointUrl);

        return $this->save($this->of($client) ?? new Stream, $client, $deliveryMethod, $endpointUrl, null, self::EVENTS, Stream::OPERATOR, $actorId);
    }

    /**
     * How the client's stream names people in its SETs: complex (person and
     * session) or iss_sub (the person only).
     *
     * @param  string|null  $actorId  who set it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException
     */
    public function setSubjectFormat(Client $client, string $subjectFormat, ?string $actorId = null): void
    {
        $this->checkMayHaveOne($client);
        $this->validation->make(['subject_format' => $subjectFormat], ['subject_format' => [Rule::in([Stream::COMPLEX, Stream::ISS_SUB])]], [
            'subject_format' => 'The subject format (subject_format) is complex (the person and the session) or iss_sub (the person only).',
        ])->validate();

        $stream = $this->of($client) ?? throw ValidationException::withMessages(['subject_format' => 'There is no stream to set the subject format (subject_format) of.']);
        $stream->forceFill(['subject_format' => $subjectFormat]);

        if ($stream->isDirty()) {
            $stream->save();
            $this->events->dispatch(new ProviderChanged(ProviderChanged::STREAM_SET, $client->id, $actorId, ['subject_format' => $subjectFormat]));
        }
    }

    /**
     * The client's stream goes, and the SETs it was still owed are cancelled.
     *
     * @param  string|null  $actorId  who removed it: a person's ID, or null for an operator, the host's code or the client itself (the management API)
     */
    public function remove(Client $client, ?string $actorId = null): void
    {
        $this->db->transaction(function () use ($client, $actorId) {
            if (Stream::query()->where('client_id', $client->id)->delete() > 0) {
                $this->events->dispatch(new ProviderChanged(ProviderChanged::STREAM_REMOVED, $client->id, $actorId, []));
            }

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

    /**
     * The stream just saved, checked against its client read again with a
     * shared lock, which a registration's lock on it (Clients::register())
     * waits for and makes this wait for: either the registration commits
     * first and this finds the token revoked or the client unable to manage
     * a stream, or this does and the registration removes the stream. The
     * token live, the client confidential with client_credentials and
     * ssf.manage.
     *
     * @throws MayNoLongerManageStream and the stream isn't kept
     */
    private function stillManagedWith(AccessToken $token): void
    {
        $client = Client::query()->sharedLocked($token->client_id)->first();
        // Locked, so a revocation that committed while this waited on the client is seen, whatever snapshot the transaction began with.
        $live = AccessToken::query()->whereKey($token->id)->tap(new LiveToken($this->clock->now()))->sharedLock()->first(['id']) !== null;

        if (! $live || $client === null || ! $client->confidential() || ! $client->handlesGrant('client_credentials') || ! $client->hasScope('ssf.manage')) {
            throw new MayNoLongerManageStream;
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

    /**
     * @param  list<string>  $events
     * @param  string|null  $actorId  who set it, in the audit log: never the client, whose own stream is nobody's
     */
    private function save(Stream $stream, Client $client, string $deliveryMethod, ?string $endpointUrl, #[SensitiveParameter] ?string $authorizationHeader, array $events, string $createdBy, ?string $actorId = null): Stream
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
        $this->events->dispatch(new ProviderChanged(ProviderChanged::STREAM_SET, $client->id, $actorId, [
            'delivery_method' => $deliveryMethod,
            'endpoint_url' => $stream->endpoint_url,
            'created_by' => $createdBy,
        ]));

        return $stream;
    }
}
