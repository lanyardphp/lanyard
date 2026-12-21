<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Contracts\People;
use Lanyard\Models\Client;
use Psr\Clock\ClockInterface;

/**
 * People asking to use a client that doesn't admit them, and the decision
 * on each. Only a requestable client takes requests, so a closed app isn't
 * shown to everyone. An approval assigns the person to the client
 * (Assignments), until an expiry only when the approver gives one. Each
 * change says so (AccessChanged), by ID, never with its reason.
 */
final readonly class AccessRequests
{
    /** A reason's longest, in characters, as its column holds it. */
    public const int REASON_MAX_LENGTH = 500;

    public function __construct(
        private DatabaseManager $db,
        private Access $access,
        private Assignments $assignments,
        private Expiries $expiries,
        private People $people,
        private ClockInterface $clock,
        private Dispatcher $events,
    ) {}

    /** Let people the client doesn't admit ask to use it, or stop them asking. Pending requests stay to be decided. */
    public function setRequestable(Client $client, bool $requestable, ?string $actorId): void
    {
        if ($client->requestable === $requestable) {
            return;
        }

        $client->forceFill(['requestable' => $requestable])->save();
        $this->events->dispatch(new AccessChanged(AccessChanged::CLIENT_REQUESTABLE_SET, null, $actorId, ['client_id' => $client->id, 'requestable' => $requestable ? 'yes' : 'no']));
    }

    /**
     * The person asks to use the client, giving a reason if they like. A
     * client that doesn't exist, is revoked, isn't requestable or already
     * admits them gets one refusal, the same for each, so nobody can tell a
     * hidden app from an unknown one. Asking while a request is pending
     * returns that one; after a denial they may ask again.
     *
     * @throws ValidationException
     */
    public function request(string $userId, string $clientId, ?string $reason): AccessRequest
    {
        $reason = $this->reason($reason);

        return $this->db->transaction(function () use ($userId, $clientId, $reason) {
            // Locked, so two requests at once can't each find none pending.
            $client = Client::query()->lockedForUpdate($clientId)->first();

            if ($client === null || $client->revoked || ! $client->requestable || $this->access->mayUse($userId, $client)) {
                throw ValidationException::withMessages(['client_id' => 'There is no app with that ID you can ask to use (client_id).']);
            }

            $pending = $this->pendingFor($userId, $client);

            if ($pending !== null) {
                return $pending;
            }

            $request = AccessRequest::query()->forceCreate(['user_id' => $userId, 'client_id' => $client->id, 'reason' => $reason, 'state' => RequestState::Pending]);
            $this->changed(AccessChanged::REQUESTED, $request, $userId);

            return $request;
        });
    }

    /**
     * Approve a pending request: the person who asked is assigned to the
     * client, or their assignment (an expired one, say) is renewed, until
     * the expiry only when one is given. The approver is someone People
     * finds by ID, never who asked, recorded on the request and the
     * assignment.
     *
     * @throws ValidationException
     */
    public function approve(int $id, ?string $approverId, DateTimeInterface|string|null $expires): AccessRequest
    {
        $request = $this->pendingRequest($id);
        $approverId = $this->approver($request, $approverId);
        $expiresAt = $this->expiries->parse($expires);

        return $this->db->transaction(function () use ($request, $approverId, $expiresAt) {
            $this->decide($request, RequestState::Approved, $approverId, ['access_expires_at' => $expiresAt]);
            $this->changed(AccessChanged::REQUEST_APPROVED, $request, $approverId, ['expires_at' => $expiresAt?->toIso8601ZuluString()]);
            $this->assignments->assignApproved($request->client, $request->user_id, $expiresAt, $approverId);

            return $request;
        });
    }

    /**
     * Deny a pending request, giving a reason if the approver likes; the
     * person may ask again. The approver is required as for approve().
     *
     * @throws ValidationException
     */
    public function deny(int $id, ?string $approverId, ?string $reason): AccessRequest
    {
        $request = $this->pendingRequest($id);
        $approverId = $this->approver($request, $approverId);

        $this->decide($request, RequestState::Denied, $approverId, ['decision_reason' => $this->reason($reason)]);
        $this->changed(AccessChanged::REQUEST_DENIED, $request, $approverId);

        return $request;
    }

    /**
     * Deny every request of theirs still waiting, with no approver: when
     * they're offboarded, whose actor (or null, from an operator or the
     * host's code) is recorded as deciding each. One decided meanwhile stays
     * as it was decided.
     *
     * @return int how many it denied
     */
    public function closePending(string $userId, ?string $actorId): int
    {
        $closed = 0;

        foreach (AccessRequest::query()->pending()->where('user_id', $userId)->orderBy('id')->get() as $request) {
            try {
                $this->decide($request, RequestState::Denied, $actorId, []);
            } catch (ValidationException) {
                continue;
            }

            $this->changed(AccessChanged::REQUEST_DENIED, $request, $actorId);
            $closed++;
        }

        return $closed;
    }

    /** Whether the person asked to use the client and the request waits for a decision. */
    public function hasPending(string $userId, Client $client): bool
    {
        return $this->pendingFor($userId, $client) !== null;
    }

    /** @return Collection<int, AccessRequest> the requests waiting for a decision, oldest first, each with its client */
    public function listPending(): Collection
    {
        return AccessRequest::query()->pending()->with('client')->orderBy('id')->get();
    }

    private function pendingFor(string $userId, Client $client): ?AccessRequest
    {
        return AccessRequest::query()->pending()->firstWhere(['user_id' => $userId, 'client_id' => $client->id]);
    }

    /** @throws ValidationException */
    private function pendingRequest(int $id): AccessRequest
    {
        return AccessRequest::query()->pending()->with('client')->find($id) ?? throw self::noPendingRequest($id);
    }

    /**
     * Who decides: someone People finds, and not who asked.
     *
     * @return string their ID, as People has it
     *
     * @throws ValidationException
     */
    private function approver(AccessRequest $request, ?string $approverId): string
    {
        $approver = $approverId === null ? null : $this->people->find($approverId);

        if ($approver === null) {
            throw ValidationException::withMessages(['approver' => 'A decision names who made it (approver), someone who signs in here.']);
        }

        $approverId = (string) $approver->getAuthIdentifier();

        if ($approverId === $request->user_id) {
            throw ValidationException::withMessages(['approver' => 'Nobody decides their own request (approver).']);
        }

        return $approverId;
    }

    /**
     * Decided now, unless someone decided it since it was read: one
     * statement, so of two decisions at once only one stands.
     *
     * @param  array<string, mixed>  $decision
     *
     * @throws ValidationException
     */
    private function decide(AccessRequest $request, RequestState $state, ?string $approverId, array $decision): void
    {
        $decided = AccessRequest::query()->whereKey($request->id)->pending()
            ->update(['state' => $state->value, 'decided_by' => $approverId, 'decided_at' => $this->clock->now(), ...$decision]);

        if ($decided === 0) {
            throw self::noPendingRequest($request->id);
        }

        $request->refresh();
    }

    /**
     * A reason as given, or null for none. lanyard:access-requests prints
     * it in an operator's terminal, so text with a control character (a
     * line break, an escape sequence) or that isn't UTF-8 is refused.
     *
     * @throws ValidationException
     */
    private function reason(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        if (preg_match('/\A\P{Cc}*\z/u', $reason) !== 1) {
            throw ValidationException::withMessages(['reason' => 'A reason (reason) is text without control characters, such as a line break.']);
        }

        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw ValidationException::withMessages(['reason' => 'A reason (reason) is at most '.self::REASON_MAX_LENGTH.' characters.']);
        }

        return $reason;
    }

    /** @param  array<string, string|null>  $details */
    private function changed(string $change, AccessRequest $request, ?string $actorId, array $details = []): void
    {
        $this->events->dispatch(new AccessChanged($change, $request->user_id, $actorId, ['request_id' => $request->id, 'client_id' => $request->client_id, ...$details]));
    }

    private static function noPendingRequest(int $id): ValidationException
    {
        return ValidationException::withMessages(['id' => "There is no pending access request {$id} (id)."]);
    }
}
