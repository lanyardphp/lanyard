<?php

namespace Lanyard\Keyring\Listeners;

use Illuminate\Contracts\Auth\Authenticatable;
use Keyring\Activity\SecurityLog;
use Keyring\Enums\Severity;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Contracts\People;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Events\LogoutDelivered;
use Lanyard\Events\LogoutFailed;
use Lanyard\Events\RefreshTokenReused;
use Lanyard\Events\SignalReceived;
use Lanyard\Events\TokenIssued;

/**
 * What Lanyard does goes in Keyring's security log, next to the sign ins it
 * follows from: tokens issued, refresh tokens used twice, signals received, back-channel
 * logout tokens delivered or given up on, directory calls (lanyard/directory, when installed: its
 * event is named by a class constant, which loads nothing), and changes to
 * a person's access. By ID only, never a token. Each entry is the person's
 * it's about, so a force delete takes it with the rest of theirs, and its
 * type is unlisted (TYPES), so it stays off their own activity list: an
 * app's server or an admin did it, not them.
 */
final readonly class RecordInSecurityLog
{
    /** Added to keyring.security_log.unlisted when the adapter boots. */
    public const array TYPES = [
        'lanyard.token_issued',
        'lanyard.refresh_token_reused',
        'lanyard.signal_received',
        'lanyard.logout_delivered',
        'lanyard.logout_failed',
        'lanyard.directory.lookup',
        'lanyard.directory.invite',
        'lanyard.access.'.AccessChanged::MEMBER_ADDED,
        'lanyard.access.'.AccessChanged::MEMBER_REMOVED,
        'lanyard.access.'.AccessChanged::MEMBER_EXPIRY_SET,
        'lanyard.access.'.AccessChanged::ASSIGNED,
        'lanyard.access.'.AccessChanged::UNASSIGNED,
        'lanyard.access.'.AccessChanged::ASSIGNMENT_EXPIRY_SET,
        'lanyard.access.'.AccessChanged::REQUESTED,
        'lanyard.access.'.AccessChanged::REQUEST_APPROVED,
        'lanyard.access.'.AccessChanged::REQUEST_DENIED,
    ];

    public function __construct(private SecurityLog $log, private People $people) {}

    /** @return array<class-string, string> */
    public function subscribe(): array
    {
        return [
            TokenIssued::class => 'tokenIssued',
            RefreshTokenReused::class => 'refreshTokenReused',
            SignalReceived::class => 'signalReceived',
            LogoutDelivered::class => 'logoutDelivered',
            LogoutFailed::class => 'logoutFailed',
            DirectoryCalled::class => 'directoryCalled',
            AccessChanged::class => 'accessChanged',
        ];
    }

    public function tokenIssued(TokenIssued $event): void
    {
        $this->log->record('lanyard.token_issued', $this->person($event->userId), meta: [
            'client_id' => $event->clientId,
            'grant_type' => $event->grantType,
            'idp_session_id' => $event->idpSessionId,
        ]);
    }

    /** A refresh token used a second time: its chain is revoked, and someone may have taken it from the client. */
    public function refreshTokenReused(RefreshTokenReused $event): void
    {
        $this->log->record('lanyard.refresh_token_reused', $this->person($event->userId), meta: [
            'client_id' => $event->clientId,
            'chain_id' => $event->chainId,
            'idp_session_id' => $event->idpSessionId,
        ], severity: Severity::Warning);
    }

    /**
     * A security event token a registered sender pushed: a warning when it
     * signed the person out everywhere, else about nobody (a type that signs
     * nobody out, or nobody Lanyard knows).
     */
    public function signalReceived(SignalReceived $event): void
    {
        $this->log->record('lanyard.signal_received', $this->person($event->userId), meta: [
            'issuer' => $event->issuer,
            'client_id' => $event->clientId,
            'event_type' => $event->eventType,
            'jti' => $event->jti,
        ], severity: $event->userId === null ? null : Severity::Warning);
    }

    public function logoutDelivered(LogoutDelivered $event): void
    {
        $this->log->record('lanyard.logout_delivered', $this->person($event->userId), meta: [
            'client_id' => $event->clientId,
            'idp_session_id' => $event->idpSessionId,
            'security_event_id' => $event->securityEventId,
        ]);
    }

    public function logoutFailed(LogoutFailed $event): void
    {
        $this->log->record('lanyard.logout_failed', $this->person($event->userId), meta: [
            'client_id' => $event->clientId,
            'idp_session_id' => $event->idpSessionId,
            'security_event_id' => $event->securityEventId,
            'error' => $event->error,
        ], severity: Severity::Warning);
    }

    /** Which client, what it did, and what about: lanyard.directory.lookup, lanyard.directory.invite. */
    public function directoryCalled(DirectoryCalled $event): void
    {
        $this->log->record("lanyard.directory.{$event->action}", $this->person($event->userId), meta: [
            'client_id' => $event->clientId,
            'client' => $event->clientName,
            ...$event->meta,
        ]);
    }

    /**
     * Added to a group or taken out of one, assigned to a client or no
     * longer, asking to use a client and the decision on it
     * (lanyard.access.member_added, …, lanyard.access.request_denied), and
     * by whom (by, an ID; null for an operator or the host's code). A change
     * to a group or a client as a whole is about nobody, so it isn't logged
     * here.
     */
    public function accessChanged(AccessChanged $event): void
    {
        if ($event->userId === null) {
            return;
        }

        $this->log->record("lanyard.access.{$event->change}", $this->person($event->userId), meta: [...$event->details, 'by' => $event->actorId]);
    }

    /**
     * As Lanyard finds people. Nobody for a client's own token or a lookup,
     * and nobody once the guard no longer loads them: the sign outs a delete
     * announces (soft or force) name nobody, and nothing of theirs is in them.
     */
    private function person(?string $userId): ?Authenticatable
    {
        return $userId === null ? null : $this->people->find($userId);
    }
}
