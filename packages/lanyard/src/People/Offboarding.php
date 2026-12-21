<?php

namespace Lanyard\People;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\Members;
use Lanyard\Admin\AdminRoles;
use Lanyard\Consent\Consents;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Events\PersonChanged;
use Lanyard\OAuth\Revocations;

/**
 * Offboarding someone, in one call: they're signed out everywhere (their
 * host sessions, so each IdP session ends and every app is told, then every
 * code and token of theirs), and lose every group, assignment, consent and
 * admin role, and their waiting access requests are denied, each through the
 * class that owns it, so apps hear access removed and each is its own audit
 * row by the actor. One person_offboarded row (PersonChanged) carries the
 * reason.
 *
 * Lanyard doesn't know whom the host turns away, so the host stops the
 * person signing in first (Keyring::allowSignInWhen(), say), or they could
 * sign in again and be given what's open to everyone. Each part can run
 * again: offboarding someone twice finishes what a failure left.
 */
final readonly class Offboarding
{
    public function __construct(
        private People $people,
        private HostSessions $sessions,
        private Revocations $revocations,
        private Members $members,
        private Assignments $assignments,
        private Consents $consents,
        private AdminRoles $roles,
        private AccessRequests $requests,
        private Dispatcher $events,
    ) {}

    /**
     * @param  string|null  $actorId  who offboarded them: a person's ID, or null for an operator or the host's code
     * @param  string  $reason  why, as AdminRoles::reason() takes it
     *
     * @throws ValidationException without a reason, or for someone the host doesn't know
     */
    public function offboard(string $userId, ?string $actorId, string $reason): void
    {
        $reason = AdminRoles::reason($reason);

        if ($this->people->find($userId) === null) {
            throw ValidationException::withMessages(['person' => 'Nobody here has that ID (person).']);
        }

        $this->sessions->signOutEverywhere($userId);
        $this->revocations->ofPerson($userId);
        $this->members->removeEverywhere($userId, $actorId);
        $this->assignments->unassignPersonEverywhere($userId, $actorId);
        $this->consents->withdrawAll($userId, $actorId);
        $this->roles->revokeAll($userId, $actorId);
        $this->requests->closePending($userId, $actorId);

        $this->events->dispatch(new PersonChanged(PersonChanged::OFFBOARDED, $userId, $actorId, reason: $reason));
    }
}
