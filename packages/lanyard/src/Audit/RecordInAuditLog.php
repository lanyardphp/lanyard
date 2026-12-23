<?php

namespace Lanyard\Audit;

use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Events\AccessReviewChanged;
use Lanyard\Events\AdminRoleChanged;
use Lanyard\Events\ConsentGiven;
use Lanyard\Events\ConsentWithdrawn;
use Lanyard\Events\LogoutDelivered;
use Lanyard\Events\LogoutFailed;
use Lanyard\Events\PersonChanged;
use Lanyard\Events\ProviderChanged;
use Lanyard\Events\RefreshTokenReused;
use Lanyard\Events\SignalReceived;
use Lanyard\Events\TokenIssued;

/**
 * What Lanyard's events say, in the audit log, one row each: a governance
 * change (its action is AccessChanged's, ProviderChanged's,
 * AdminRoleChanged's, AccessReviewChanged's or the host's PersonChanged's
 * change), an app sign in (a code redeemed; a refresh or a client's own
 * token is none), a refresh token used twice, a signal received, a logout token delivered or given up on, and
 * consent given or withdrawn. A sign in and consent given are the person's
 * own doing; what Lanyard noticed or sent is nobody's.
 *
 * @internal
 */
final readonly class RecordInAuditLog
{
    /** AuditLog's names, for code that still reads them here. */
    public const string SIGNED_IN = AuditLog::SIGNED_IN;

    public const string REFRESH_TOKEN_REUSED = AuditLog::REFRESH_TOKEN_REUSED;

    public const string SIGNAL_RECEIVED = AuditLog::SIGNAL_RECEIVED;

    public const string LOGOUT_DELIVERED = AuditLog::LOGOUT_DELIVERED;

    public const string LOGOUT_FAILED = AuditLog::LOGOUT_FAILED;

    public const string CONSENT_GIVEN = AuditLog::CONSENT_GIVEN;

    public const string CONSENT_WITHDRAWN = AuditLog::CONSENT_WITHDRAWN;

    public function __construct(private AuditLog $log) {}

    /** @return array<class-string, string> */
    public function subscribe(): array
    {
        return [
            AccessChanged::class => 'accessChanged',
            ProviderChanged::class => 'providerChanged',
            AdminRoleChanged::class => 'adminRoleChanged',
            AccessReviewChanged::class => 'accessReviewChanged',
            PersonChanged::class => 'personChanged',
            TokenIssued::class => 'tokenIssued',
            RefreshTokenReused::class => 'refreshTokenReused',
            SignalReceived::class => 'signalReceived',
            LogoutDelivered::class => 'logoutDelivered',
            LogoutFailed::class => 'logoutFailed',
            ConsentGiven::class => 'consentGiven',
            ConsentWithdrawn::class => 'consentWithdrawn',
        ];
    }

    /** The client and group it was about in their columns; the rest of what it says in the details. */
    public function accessChanged(AccessChanged $event): void
    {
        $clientId = $event->details['client_id'] ?? null;
        $groupId = $event->details['group_id'] ?? null;

        $this->log->record(
            $event->change,
            $event->actorId,
            $event->userId,
            $clientId === null ? null : (string) $clientId,
            $groupId === null ? null : (int) $groupId,
            array_diff_key($event->details, ['client_id' => true, 'group_id' => true]),
        );
    }

    public function providerChanged(ProviderChanged $event): void
    {
        $this->log->record($event->change, $event->actorId, null, $event->clientId, details: $event->details);
    }

    /** Whose role it is, the group or client it's scoped to, and an activation's reason in the reason column. */
    public function adminRoleChanged(AdminRoleChanged $event): void
    {
        $this->log->record($event->change, $event->actorId, $event->userId, $event->clientId, $event->groupId, ['role' => $event->role, ...$event->details], $event->reason);
    }

    /** The review's group or client, whom a decision is about, and the reviewer's reason in the reason column. */
    public function accessReviewChanged(AccessReviewChanged $event): void
    {
        $this->log->record($event->change, $event->actorId, $event->userId, $event->clientId, $event->groupId, ['review_id' => $event->reviewId, ...$event->details], $event->reason);
    }

    public function personChanged(PersonChanged $event): void
    {
        $this->log->record($event->change, $event->actorId, $event->userId, details: $event->details, reason: $event->reason);
    }

    public function tokenIssued(TokenIssued $event): void
    {
        if ($event->grantType !== 'authorization_code') {
            return;
        }

        $this->log->record(AuditLog::SIGNED_IN, $event->userId, $event->userId, $event->clientId, details: [
            'acr' => $event->acr,
            'amr' => $event->amr,
            'idp_session_id' => $event->idpSessionId,
        ]);
    }

    public function refreshTokenReused(RefreshTokenReused $event): void
    {
        $this->log->record(AuditLog::REFRESH_TOKEN_REUSED, null, $event->userId, $event->clientId, details: [
            'chain_id' => $event->chainId,
            'idp_session_id' => $event->idpSessionId,
        ]);
    }

    public function signalReceived(SignalReceived $event): void
    {
        $this->log->record(AuditLog::SIGNAL_RECEIVED, null, $event->userId, $event->clientId, details: [
            'issuer' => $event->issuer,
            'event_type' => $event->eventType,
            'jti' => $event->jti,
        ]);
    }

    public function logoutDelivered(LogoutDelivered $event): void
    {
        $this->log->record(AuditLog::LOGOUT_DELIVERED, null, $event->userId, $event->clientId, details: [
            'idp_session_id' => $event->idpSessionId,
            'security_event_id' => $event->securityEventId,
        ]);
    }

    public function logoutFailed(LogoutFailed $event): void
    {
        $this->log->record(AuditLog::LOGOUT_FAILED, null, $event->userId, $event->clientId, details: [
            'idp_session_id' => $event->idpSessionId,
            'security_event_id' => $event->securityEventId,
            'error' => $event->error,
        ]);
    }

    public function consentGiven(ConsentGiven $event): void
    {
        $this->log->record(AuditLog::CONSENT_GIVEN, $event->userId, $event->userId, $event->clientId, details: [
            'resource' => $event->resource,
            'scopes' => $event->scopes,
        ]);
    }

    public function consentWithdrawn(ConsentWithdrawn $event): void
    {
        $this->log->record(AuditLog::CONSENT_WITHDRAWN, $event->actorId, $event->userId, $event->clientId);
    }
}
