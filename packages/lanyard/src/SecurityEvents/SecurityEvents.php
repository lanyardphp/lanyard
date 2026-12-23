<?php

namespace Lanyard\SecurityEvents;

use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lanyard\Access\Access;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\OAuth\Revocations;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * The security-event pipeline: one row per thing that happened, aimed at
 * one IdP session, at one person's access to one client, at one person or
 * at one stream, and what it owes the clients concerned, in the outbox
 * (event_deliveries): a back-channel logout token per client session row
 * (LogoutDeliveries), and a SET per stream (SsfDeliveries), as CaepEvents
 * maps them.
 */
final readonly class SecurityEvents
{
    public const string SESSION_ENDED = 'session.ended';

    public const string ACCESS_REMOVED = 'access.removed';

    public const string MINIMUM_RAISED = 'minimum.raised';

    /** The person took back what they allowed a client (YourAgents::withdraw()). */
    public const string CONSENT_WITHDRAWN = 'consent.withdrawn';

    /** The client was retired (Clients::retire()): everyone signed in to it is signed out of it. */
    public const string CLIENT_RETIRED = 'client.retired';

    public const string CREDENTIAL_CHANGED = 'credential.changed';

    public const string ASSURANCE_CHANGED = 'assurance.changed';

    /** The IdP accepted a signal a registered sender pushed (Lanyard\Signals\ReceivedSignals). */
    public const string SIGNAL_RECEIVED = 'signal.received';

    /** A stream's receiver asked to verify it (SSF 1.0 section 8.1.4.2). */
    public const string STREAM_VERIFICATION = 'stream.verification';

    public const string SESSION_TARGET = 'session';

    public const string GRANT_TARGET = 'grant';

    public const string USER_TARGET = 'user';

    public const string STREAM_TARGET = 'stream';

    public const string CLIENT_TARGET = 'client';

    /** What a receiver's admin is told (reason_admin) when the person is signed out of their app alone, with no IdP session ending. */
    private const array SIGNED_OUT_OF_REASONS = [
        self::ACCESS_REMOVED => 'The person may no longer use this app.',
        self::MINIMUM_RAISED => 'The minimum assurance level for this app was raised.',
        self::CONSENT_WITHDRAWN => 'The person took back what they allowed this app.',
    ];

    /** @internal the container builds it */
    public function __construct(
        private DatabaseManager $db,
        private ClockInterface $clock,
        private Tables $tables,
        private LogoutDeliveries $deliveries,
        private Revocations $revocations,
        private SsfDeliveries $ssf,
        private CaepEvents $caep,
        private Access $access,
    ) {}

    /**
     * These IdP sessions ended, inside the caller's transaction: an event for
     * each, their access tokens revoked, and every client with a live row in
     * them owed a logout token by its session's event.
     *
     * @param  Collection<int, string>  $sessionIds
     * @return list<string> the events' IDs
     */
    public function sessionsEnded(Collection $sessionIds): array
    {
        $eventsBySession = $sessionIds->mapWithKeys(fn (string $sessionId) => [$sessionId => (string) Str::ulid()]);
        $eventIds = array_values($eventsBySession->all());

        $this->db->table($this->tables->name('security_events'))->insert($eventsBySession
            ->map(fn (string $eventId, string $sessionId) => $this->event($eventId, self::SESSION_ENDED, self::SESSION_TARGET, ['idp_session_id' => $sessionId]))
            ->values()->all());

        $this->revocations->ofSessions($sessionIds);

        $events = $this->tables->name('security_events');
        $sessionClients = $this->tables->name('session_clients');

        $this->owe(
            $this->db->table($sessionClients)->whereIn('idp_session_id', $sessionIds),
            $this->db->table($events)->select('id')->where('type', self::SESSION_ENDED)->whereColumn("{$events}.idp_session_id", "{$sessionClients}.idp_session_id"),
            $eventIds,
        );

        $this->caep->sessionsEnded($eventIds);

        return $eventIds;
    }

    /**
     * The person's access to the client was removed, though their IdP
     * sessions go on: signed out of that client alone (signOutOf()).
     */
    public function accessRemoved(string $userId, Client $client): void
    {
        $this->signOutOf($userId, $client, self::ACCESS_REMOVED);
    }

    /**
     * A minimum level the person signs in to the client at was raised, and
     * applied now ("apply now", RaisedMinimums): signed out of that client
     * alone (signOutOf()), so they meet it when they sign in there again.
     */
    public function minimumRaised(string $userId, Client $client): void
    {
        $this->signOutOf($userId, $client, self::MINIMUM_RAISED);
    }

    /**
     * The person took back what they allowed the client (YourAgents::withdraw(),
     * inside its transaction): signed out of that client alone (signOutOf()),
     * so its earlier ID tokens no longer sign them out of the IdP without
     * asking. Their codes and tokens there are revoked by withdraw() itself,
     * so tokens other clients hold for this one's resources are left alone.
     */
    public function consentWithdrawn(string $userId, Client $client): void
    {
        $this->signOutOf($userId, $client, self::CONSENT_WITHDRAWN, revokingTokens: false);
    }

    /**
     * The client was retired, inside Clients::retire()'s transaction: an
     * event aimed at it, and a logout token owed for each live IdP session
     * it is in, sent once that commits, so everyone signed in to it is
     * signed out of it and their IdP sessions go on. Its rows are ended by
     * the event, so nothing is owed to it after. Its stream goes with it,
     * so no SET.
     */
    public function clientRetired(Client $client): void
    {
        $eventId = (string) Str::ulid();

        $this->db->table($this->tables->name('security_events'))->insert(
            $this->event($eventId, self::CLIENT_RETIRED, self::CLIENT_TARGET, ['client_id' => $client->id]),
        );

        $this->owe(
            $this->db->table($this->tables->name('session_clients'))
                ->where('client_id', $client->id)
                ->whereIn('idp_session_id', fn (Builder $sessions) => $sessions->select('id')->from($this->tables->name('sessions'))->whereNull('ended_at')),
            $eventId,
            [$eventId],
        );

        $this->db->afterCommit(fn () => $this->deliveries->send([$eventId]));
    }

    /**
     * One of the person's credentials changed, in CAEP's words (section 3.3):
     * a credential_type such as password, fido2-platform, fido2-roaming or
     * app, and a change_type of create, revoke, update or delete. Every
     * client with a stream where they have a grant, and that they may still
     * use (Access), is sent credential-change; what it does about it is its
     * own business. Reported by the adapters'
     * hooks, or by the host for any change they don't hear of.
     *
     * @throws InvalidArgumentException for a type CAEP doesn't define
     */
    public function credentialChanged(string $userId, string $credentialType, string $changeType): void
    {
        $this->caep->checkCredentialChange($credentialType, $changeType);

        $this->db->transaction(function () use ($userId, $credentialType, $changeType) {
            $eventId = (string) Str::ulid();

            $this->db->table($this->tables->name('security_events'))->insert(
                $this->event($eventId, self::CREDENTIAL_CHANGED, self::USER_TARGET, ['user_id' => $userId]),
            );

            $this->caep->credentialChanged($eventId, $userId, $credentialType, $changeType);
        });
    }

    /**
     * A code redemption told the client the level its IdP session is at (its
     * ID token's acr): kept as the level last told to the client, and every
     * other client in the session last told a different level is sent
     * assurance-level-change, up or down, and has then been told this one.
     * Only a redemption compares: a level that lapses with time sends
     * nothing (an app's max_age covers that), until a redemption shows it.
     * An acr picked from the essential values a request listed is a level
     * the session meets, not its own, so it shows a rise, never a fall.
     *
     * ponytail: two redemptions at once in one session may both tell a
     * client; it then gets the change twice. Lock the session's rows if
     * that ever matters.
     *
     * @param  array{acr: string, session: string, claims: ClaimsRequest}  $context  the code's (AuthCodes::context())
     */
    public function levelTold(string $clientId, array $context): void
    {
        $level = $context['acr'];
        $risesOnly = $context['claims']->essentialAcrValues() !== [];
        $live = fn () => $this->db->table($this->tables->name('session_clients'))->where('idp_session_id', $context['session'])->whereNull('security_event_id');

        $this->db->transaction(function () use ($clientId, $level, $risesOnly, $live, $context) {
            $now = $this->clock->now();
            $live()->where('client_id', $clientId)->update(['acr' => $level, 'updated_at' => $now]);

            $toTell = $live()->where('client_id', '<>', $clientId)->whereNotNull('acr')->where('acr', '<>', $level)->get(['client_id', 'sub', 'sid', 'acr'])
                ->filter(fn (stdClass $row) => ! $risesOnly || $this->caep->rises($row->acr, $level));

            if ($toTell->isEmpty()) {
                return;
            }

            $eventId = (string) Str::ulid();
            $this->db->table($this->tables->name('security_events'))->insert(
                $this->event($eventId, self::ASSURANCE_CHANGED, self::SESSION_TARGET, ['idp_session_id' => $context['session']]),
            );

            $told = $this->caep->levelChanged($eventId, $toTell->values(), $level);
            $live()->whereIn('client_id', $told)->update(['acr' => $level, 'updated_at' => $now]);
        });
    }

    /**
     * A received signal was accepted, inside the
     * receiver's transaction: a signal.received row with IDs only, the person
     * it names (null for nobody, or for a type that names no one) and the
     * sending app's client (null for a vendor). One that signs the person out
     * everywhere also sends session-revoked, naming them alone, to each app
     * with a stream where they have a grant, may still use (Access) and have
     * no live session; an app they
     * are signed in to is told as the sign-out ends that session, with its
     * sid. So each app gets one SET: call this before the sign-out.
     */
    public function signalReceived(?string $userId, ?string $senderClientId, bool $signsOut): void
    {
        $eventId = (string) Str::ulid();

        $this->db->table($this->tables->name('security_events'))->insert(
            $this->event($eventId, self::SIGNAL_RECEIVED, self::USER_TARGET, [
                'user_id' => $userId,
                'client_id' => $senderClientId,
                'reason' => $signsOut ? (string) json_encode(['en' => 'A security signal signed the person out everywhere.']) : null,
            ]),
        );

        if ($signsOut && $userId !== null) {
            $this->caep->signedOutEverywhere($eventId, $userId);
        }
    }

    /** A stream's receiver asked to verify it: a verification event, sent on that stream alone. */
    public function verificationRequested(Stream $stream, ?string $state): void
    {
        $this->db->transaction(function () use ($stream, $state) {
            $eventId = (string) Str::ulid();

            $this->db->table($this->tables->name('security_events'))->insert(
                $this->event($eventId, self::STREAM_VERIFICATION, self::STREAM_TARGET, ['client_id' => $stream->client_id, 'stream_id' => $stream->id]),
            );

            $this->ssf->verify($eventId, $stream, $state);
        });
    }

    /**
     * Forget the events older than then that no delivery still waits on.
     *
     * @return int how many
     */
    public function prune(DateTimeInterface $occurredBefore): int
    {
        return $this->db->table($this->tables->name('security_events'))
            ->where('occurred_at', '<', UtcDateTime::of($occurredBefore))
            ->whereNotExists(fn (Builder $deliveries) => $deliveries->from($this->tables->name('event_deliveries'))
                ->whereColumn('event_id', $this->tables->name('security_events').'.id')
                ->where('status', LogoutDeliveryState::Pending))
            ->delete();
    }

    /**
     * An event of this type aimed at the person's access to the client,
     * though their IdP sessions go on: their access tokens at that client
     * stop working, and the client is owed a logout token for each of their
     * live IdP sessions it is in. Signing in to it again starts afresh,
     * under a new sid. Its stream is told (session-revoked) for a removal,
     * and otherwise only about someone who may still use it ("apply now"
     * reads grants, which outlive access, and a former member may still
     * withdraw their consent): a client someone lost is told once, by the
     * removal, and nothing more (CaepEvents). A caller that revokes
     * the tokens its own way passes revokingTokens false.
     */
    private function signOutOf(string $userId, Client $client, string $type, bool $revokingTokens = true): void
    {
        $eventId = $this->db->transaction(function () use ($userId, $client, $type, $revokingTokens) {
            $eventId = (string) Str::ulid();

            $this->db->table($this->tables->name('security_events'))->insert(
                $this->event($eventId, $type, self::GRANT_TARGET, ['user_id' => $userId, 'client_id' => $client->id, 'reason' => (string) json_encode(['en' => self::SIGNED_OUT_OF_REASONS[$type]])]),
            );

            if ($revokingTokens) {
                $this->revocations->ofPersonAt($userId, $client);
            }

            $this->owe(
                $this->db->table($this->tables->name('session_clients'))
                    ->where('client_id', $client->id)
                    ->whereIn('sub', fn (Builder $subjects) => $subjects->select('sub')->from($this->tables->name('subjects'))
                        ->where(['sector' => $client->subjectSector(), 'user_id' => $userId]))
                    ->whereIn('idp_session_id', fn (Builder $sessions) => $sessions->select('id')->from($this->tables->name('sessions'))
                        ->whereNull('ended_at')),
                $eventId,
                [$eventId],
            );

            if ($type === self::ACCESS_REMOVED || $this->access->mayUse($userId, $client)) {
                $this->caep->signedOutOf($eventId, $userId, $client);
            }

            return $eventId;
        });

        $this->db->afterCommit(fn () => $this->deliveries->send([$eventId]));
    }

    /**
     * The live rows among these are ended by their event, so signing in to
     * the client again starts under a new sid, and each is owed a logout
     * token by it: the event is named on the rows first, and the deliveries
     * are for exactly the rows that took it, whatever happens meanwhile.
     *
     * @param  string|Builder  $eventId  the event, or a subquery giving each row's
     * @param  list<string>  $eventIds  the events $eventId can give
     */
    private function owe(Builder $sessionClients, string|Builder $eventId, array $eventIds): void
    {
        (clone $sessionClients)->whereNull('security_event_id')->update([
            'security_event_id' => $eventId,
            'updated_at' => $this->clock->now(),
        ]);

        $this->deliveries->owe($sessionClients->whereIn('security_event_id', $eventIds));
    }

    /**
     * @param  array<string, string|null>  $target
     * @return array<string, mixed>
     */
    private function event(string $id, string $type, string $targetType, array $target): array
    {
        $now = UtcDateTime::now($this->clock);

        return ['id' => $id, 'type' => $type, 'target_type' => $targetType, ...$target, 'txn' => (string) Str::uuid(), 'occurred_at' => $now, 'created_at' => $now];
    }
}
