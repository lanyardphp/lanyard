<?php

namespace Lanyard\SecurityEvents;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lanyard\Access\Access;
use Lanyard\Contracts\Assurance;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use Lanyard\Tables;
use stdClass;

/**
 * The CAEP mapping: which of SecurityEvents'
 * events each client with a stream is sent, as which CAEP event, owed
 * through SsfDeliveries inside the event's transaction. Back-channel logout
 * goes on beside it, whether a client has a stream or not.
 *
 * - session.ended: session-revoked, with the client's sid in that session;
 * - access.removed, minimum.raised and consent.withdrawn: session-revoked, person-wide at that client (the last two only while the person may still use it);
 * - signal.received that signs the person out: session-revoked, person-wide, to every client they have a grant at, may still use and have no live session at;
 * - credential.changed: credential-change, to every client the person has a grant at and may still use;
 * - assurance.changed: assurance-level-change, to each other client in the session.
 *
 * @internal
 */
final readonly class CaepEvents
{
    /** CAEP 1.0 section 3.3's credential_type values. */
    public const array CREDENTIAL_TYPES = ['password', 'pin', 'x509', 'fido2-platform', 'fido2-roaming', 'fido-u2f', 'verifiable-credential', 'phone-voice', 'phone-sms', 'app'];

    /** CAEP 1.0 section 3.3's change_type values. */
    public const array CHANGE_TYPES = ['create', 'revoke', 'update', 'delete'];

    /** The acr values CAEP's NIST-AAL namespace names (section 3.4); any other level goes out in a namespace of the issuer's. */
    private const array NIST_AAL = ['aal1' => 'nist-aal1', 'aal2' => 'nist-aal2', 'aal3' => 'nist-aal3'];

    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private SsfDeliveries $ssf,
        private Assurance $assurance,
        private Tokens $tokens,
        private Access $access,
    ) {}

    /**
     * Each session's event: session-revoked to every client with a stream
     * that was in the session, naming it by the sid that client was given.
     *
     * @param  list<string>  $eventIds  session.ended events, named on the session rows they ended
     */
    public function sessionsEnded(array $eventIds): void
    {
        $sessionClients = $this->tables->name('session_clients');

        $this->db->table($sessionClients)
            ->whereIn('security_event_id', $eventIds)
            ->whereIn('client_id', fn (Builder $streams) => $streams->select('client_id')->from($this->tables->name('streams')))
            ->get(['security_event_id', 'client_id', 'sub', 'sid'])
            ->groupBy('security_event_id')
            ->each(fn (Collection $rows, string $eventId) => $this->ssf->enqueue($eventId, Streams::SESSION_REVOKED, $rows
                ->map(fn (stdClass $row) => ['client_id' => $row->client_id, 'sub' => $row->sub, 'sid' => $row->sid])));
    }

    /** The person was signed out of the client alone: session-revoked, naming them and no session. */
    public function signedOutOf(string $eventId, string $userId, Client $client): void
    {
        $this->ssf->enqueue($eventId, Streams::SESSION_REVOKED, $this->grants()->where(['user_id' => $userId, 'client_id' => $client->id])->get(['client_id', 'sub'])
            ->map(fn (stdClass $grant) => ['client_id' => $grant->client_id, 'sub' => $grant->sub]));
    }

    /**
     * A received signal signs the person out everywhere: session-revoked,
     * naming them and no session, to every client they have a grant at, may
     * still use (Access) and have no live session row at. A client in a live session of theirs is told by
     * that session's end (sessionsEnded()), as the sign-out ends it.
     *
     * ponytail: a person an app knows only through an agent (no grant) isn't
     * told; its cached introspection answers live out their 30 seconds.
     */
    public function signedOutEverywhere(string $eventId, string $userId): void
    {
        $grants = $this->tables->name('grants');
        $sessionClients = $this->tables->name('session_clients');

        $this->ssf->enqueue($eventId, Streams::SESSION_REVOKED, $this->grantsAtClientsUsableBy($userId)
            ->whereNotExists(fn (Builder $live) => $live->from($sessionClients)
                ->whereColumn("{$sessionClients}.client_id", "{$grants}.client_id")
                ->whereColumn("{$sessionClients}.sub", "{$grants}.sub")
                ->whereNull("{$sessionClients}.security_event_id")
                ->whereIn("{$sessionClients}.idp_session_id", fn (Builder $sessions) => $sessions->select('id')->from($this->tables->name('sessions'))->whereNull('ended_at')))
            ->get(['client_id', 'sub'])
            ->map(fn (stdClass $grant) => ['client_id' => $grant->client_id, 'sub' => $grant->sub]));
    }

    /** @throws InvalidArgumentException for a credential_type or change_type CAEP doesn't define */
    public function checkCredentialChange(string $credentialType, string $changeType): void
    {
        if (! in_array($credentialType, self::CREDENTIAL_TYPES, true)) {
            throw new InvalidArgumentException("A credential change names one of CAEP's credential types (".implode(', ', self::CREDENTIAL_TYPES)."), not \"{$credentialType}\".");
        }

        if (! in_array($changeType, self::CHANGE_TYPES, true)) {
            throw new InvalidArgumentException("A credential change is one of CAEP's change types (".implode(', ', self::CHANGE_TYPES)."), not \"{$changeType}\".");
        }
    }

    /** One of the person's credentials changed: credential-change to every client they have a grant at and may still use (Access). */
    public function credentialChanged(string $eventId, string $userId, string $credentialType, string $changeType): void
    {
        $this->ssf->enqueue($eventId, Streams::CREDENTIAL_CHANGE, $this->grantsAtClientsUsableBy($userId)->get(['client_id', 'sub'])
            ->map(fn (stdClass $grant) => ['client_id' => $grant->client_id, 'sub' => $grant->sub]), [
                'credential_type' => $credentialType,
                'change_type' => $changeType,
            ]);
    }

    /**
     * The session is now at this level: assurance-level-change to each of
     * these clients in it, from the level it was last told.
     *
     * @param  Collection<int, stdClass>  $sessionClients  rows with client_id, sub, sid and the acr each was last told
     * @return list<string> the clients it was owed to
     */
    public function levelChanged(string $eventId, Collection $sessionClients, string $level): array
    {
        return $this->ssf->enqueue($eventId, Streams::ASSURANCE_LEVEL_CHANGE, $sessionClients->map(fn (stdClass $row) => [
            'client_id' => $row->client_id,
            'sub' => $row->sub,
            'sid' => $row->sid,
            'claims' => $this->levels($row->acr, $level),
        ]));
    }

    /** Whether a session at $to is at a higher level than at $from, by the host's order. A level it no longer declares is below every other. */
    public function rises(string $from, string $to): bool
    {
        $ranks = array_flip($this->assurance->levels());

        return ($ranks[$to] ?? -1) > ($ranks[$from] ?? -1);
    }

    /**
     * CAEP 1.0 section 3.4's claims for a change between two of the host's
     * levels: NIST-AAL when both are aal1 to aal3, else the issuer as the
     * alias of a custom namespace whose levels are the acr values.
     *
     * @return array{namespace: string, current_level: string, previous_level: string, change_direction: string}
     */
    private function levels(string $previous, string $current): array
    {
        $nist = isset(self::NIST_AAL[$previous], self::NIST_AAL[$current]);

        return [
            'namespace' => $nist ? 'NIST-AAL' : $this->tokens->issuer(),
            'current_level' => $nist ? self::NIST_AAL[$current] : $current,
            'previous_level' => $nist ? self::NIST_AAL[$previous] : $previous,
            'change_direction' => $this->rises($previous, $current) ? 'increase' : 'decrease',
        ];
    }

    /** The person's grants at the clients they may use now (Access::clientsUsableBy()): a removal or an expiry leaves the grant behind. */
    private function grantsAtClientsUsableBy(string $userId): Builder
    {
        return $this->grants()->where('user_id', $userId)
            ->whereIn('client_id', $this->access->clientsUsableBy($userId)->select('id')->toBase());
    }

    private function grants(): Builder
    {
        return $this->db->table($this->tables->name('grants'));
    }
}
