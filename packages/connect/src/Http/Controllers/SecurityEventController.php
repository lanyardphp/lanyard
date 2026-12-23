<?php

namespace Lanyard\Connect\Http\Controllers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lanyard\Connect\AgentTokens;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\InvalidSecurityEvent;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Provider;
use Lanyard\Connect\Providers;
use Lanyard\Connect\ProviderUnavailable;
use Lanyard\Connect\SsoSessions;
use Psr\Log\LoggerInterface;

/**
 * Shared Signals push (RFC 8935): a provider POSTs one Security Event Token
 * per request, and its iss says which provider's keys check it. The CAEP
 * events it acts on:
 * - session-revoked ends the local sessions of that provider session, or
 *   without one every session of the person;
 * - credential-change ends every session of the person, as
 *   lanyard-connect.signals.credential_change says;
 * - assurance-level-change, unless it's an increase, forgets the step-up of
 *   the session or the person (RequireRecentVerification asks again).
 * Each of them also drops the cached introspection answers about the
 * person's agents' tokens (AgentTokens), so the provider is asked again.
 * Only sessions that began before the event are touched, so no jti store is
 * needed. Any other event or subject is acknowledged and ignored: SETs are
 * not commands (RFC 8935 3). It acts before answering, where RFC 8935 2
 * suggests after: a failure answers 500 and the provider sends it again.
 *
 * @internal
 */
class SecurityEventController
{
    public const string SESSION_REVOKED = 'https://schemas.openid.net/secevent/caep/event-type/session-revoked';

    public const string CREDENTIAL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/credential-change';

    public const string ASSURANCE_LEVEL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/assurance-level-change';

    public function __construct(
        private readonly ResponseFactory $responses,
        private readonly SsoSessions $sessions,
        private readonly Repository $config,
        private readonly AgentTokens $agentTokens,
    ) {}

    public function __invoke(Request $request, OidcClients $clients, Providers $providers, LoggerInterface $log): Response|JsonResponse
    {
        $set = $request->getContent();

        try {
            if (strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/secevent+jwt') {
                throw new InvalidSecurityEvent('invalid_request', 'Send the SET as application/secevent+jwt.');
            }

            $provider = $providers->nameOfIssuer(OidcClient::claimedIssuer($set))
                ?? throw new InvalidSecurityEvent('invalid_issuer', 'No provider here has this issuer.');
            $oidc = $clients->for($provider);
            $claims = $oidc->validateSecurityEvent($set);
        } catch (InvalidSecurityEvent $exception) {
            $log->warning('Refused a security event.', ['err' => $exception->err, 'reason' => $exception->getMessage()]);

            return $this->responses->json(['err' => $exception->err, 'description' => $exception->getMessage()], 400, ['Content-Language' => 'en']);
        } catch (ProviderUnavailable $exception) {
            // Its keys can't be fetched to check the SET: the provider sends it again after a 5xx.
            return $this->responses->json(['err' => 'temporarily_unavailable', 'description' => $exception->getMessage()], 503, ['Content-Language' => 'en']);
        }

        $this->act($oidc->provider, $claims);

        return $this->responses->noContent(202);
    }

    /** @param  array<string, mixed>  $claims  a valid SET's */
    private function act(Provider $provider, array $claims): void
    {
        $type = array_key_first($claims['events']);
        $event = $claims['events'][$type];
        $subject = $this->subject($provider, $claims['sub_id']);

        if ($subject === null) {
            return;
        }

        if (in_array($type, [self::SESSION_REVOKED, self::CREDENTIAL_CHANGE, self::ASSURANCE_LEVEL_CHANGE], true)) {
            $this->agentTokens->forget($provider, $subject['sub']);
        }

        // A late or redelivered SET is about sessions from before it happened.
        $at = min(is_int($event['event_timestamp'] ?? null) ? $event['event_timestamp'] : $claims['iat'], $claims['iat']);

        if ($type === self::SESSION_REVOKED) {
            $this->sessions->end($provider, $subject['sub'], $subject['sid'], $at);
        }

        if ($type === self::CREDENTIAL_CHANGE && $this->credentialChangeSignsOut($event)) {
            $this->sessions->end($provider, $subject['sub'], null, $at);
        }

        // A level that rose leaves the step-up; any other change forgets it.
        if ($type === self::ASSURANCE_LEVEL_CHANGE && ($event['change_direction'] ?? null) !== 'increase') {
            $this->sessions->forgetStepUp($provider, $subject['sub'], $subject['sid'], $at);
        }
    }

    /**
     * The person the SET names at this provider (iss_sub, or the user of a
     * complex subject), and the provider session when a complex subject
     * names one. Null for anyone else: an email, another issuer's subject.
     *
     * @param  array<string, mixed>  $subject
     * @return array{sub: string, sid: string|null}|null
     */
    private function subject(Provider $provider, array $subject): ?array
    {
        $complex = $subject['format'] === 'complex';
        $person = $complex ? $subject['user'] ?? null : $subject;
        $session = $complex ? $subject['session'] ?? null : null;

        if (! is_array($person) || ($person['format'] ?? null) !== 'iss_sub' || ($person['iss'] ?? null) !== $provider->issuer
            || ! is_string($person['sub'] ?? null) || $person['sub'] === '') {
            return null;
        }

        $sid = is_array($session) && ($session['format'] ?? null) === 'opaque' && is_string($session['id'] ?? null) && $session['id'] !== ''
            ? $session['id']
            : null;

        return ['sub' => $person['sub'], 'sid' => $sid];
    }

    /**
     * revoked (the default): a password changed or deleted, or any
     * credential revoked or deleted, since the old one no longer works;
     * never a credential added, or another kind updated. sign_out: every
     * change. ignore: none.
     *
     * @param  array<string, mixed>  $event
     */
    private function credentialChangeSignsOut(array $event): bool
    {
        $change = $event['change_type'] ?? null;
        $rule = $this->config->get('lanyard-connect.signals.credential_change') ?? 'revoked';

        return match ($rule) {
            'revoked' => ! ($change === 'create' || ($change === 'update' && ($event['credential_type'] ?? null) !== 'password')),
            'sign_out' => true,
            'ignore' => false,
            default => throw ConnectMisconfigured::unknownCredentialChangeRule($rule),
        };
    }
}
