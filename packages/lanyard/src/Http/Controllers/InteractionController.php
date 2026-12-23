<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Contracts\HostSessions;
use Lanyard\Http\Interactions;
use LogicException;
use Psr\Clock\ClockInterface;

/**
 * A frontend of the host's own showing Lanyard's pages (Interactions), in
 * the browser with the host's session and CSRF check, never framed and
 * never from another site (RefuseCookielessCrossSiteRequests). GET reads
 * what a page shows; POST is the person's answer, which reuses the forms'
 * own steps and says where the browser goes next ({redirect}), built from
 * what the handle stored: the authorize request's parameters, the way back
 * to the client, the logout request's validated post_logout_redirect_uri.
 * Nothing in the answer chooses it. The handle is used up only by an answer
 * that counts, so a refused one (422) can be sent again corrected. The POST
 * route holds the session's lock: of two answers at once, the second waits,
 * then finds the handle used (404).
 *
 * @phpstan-import-type Interaction from Interactions
 *
 * @internal
 */
final readonly class InteractionController
{
    public function __construct(
        private Interactions $interactions,
        private ResponseFactory $responses,
        private UrlGenerator $urls,
        private ClockInterface $clock,
        private AccessRequestController $accessRequestForm,
        private EndSessionController $endSession,
    ) {}

    /** GET {prefix}/interactions/{kind}/{handle}: kind, status (the page's) and what it shows. */
    public function show(Request $request, string $kind, string $handle): JsonResponse
    {
        $interaction = $this->interactions->find($request, $kind, $handle);

        return $this->json(['kind' => $kind, ...$interaction['page']]);
    }

    /** POST {prefix}/interactions/{kind}/{handle}: the answer, for consent, no access or the logout question. */
    public function decide(Request $request, string $kind, string $handle, AccessRequests $accessRequests, HostSessions $hostSessions): JsonResponse
    {
        $interaction = $this->interactions->find($request, $kind, $handle);

        $redirect = match ($kind) {
            Interactions::CONSENT => $this->consent($request, $interaction),
            Interactions::NO_ACCESS => $this->noAccess($request, $interaction, $accessRequests),
            Interactions::LOGOUT => $this->endSession->signOut($request, $hostSessions, $interaction['context']['redirect']),
            default => throw new LogicException("A page of kind {$kind} takes no answer: the route takes only Interactions::ANSWERED."),
        };

        $this->interactions->forget($request, $handle);

        return $this->json(['redirect' => $redirect]);
    }

    /**
     * decision allow or deny, kept for the authorize request it was asked
     * for, which AuthorizeController takes it from (ConsentController::decided()).
     *
     * @param  Interaction  $interaction
     */
    private function consent(Request $request, array $interaction): string
    {
        $decision = $request->input('decision');

        if (! in_array($decision, ['allow', 'deny'], true)) {
            throw ValidationException::withMessages(['decision' => 'A decision (decision) is allow or deny.']);
        }

        $parameters = $interaction['context']['parameters'];
        ConsentController::decide($request, $parameters, (string) $interaction['user'], $decision === 'allow', $this->clock->now()->getTimestamp());

        return $this->urls->route('lanyard.authorize', $parameters);
    }

    /**
     * decision leave goes back to the client with access_denied; without a
     * decision the person asks for access, with an optional reason, and goes
     * back to the authorize request, which shows the request pending.
     *
     * @param  Interaction  $interaction
     */
    private function noAccess(Request $request, array $interaction, AccessRequests $accessRequests): string
    {
        $decision = $request->input('decision');

        if ($decision === 'leave') {
            return $interaction['context']['back'];
        }

        if ($decision !== null) {
            throw ValidationException::withMessages(['decision' => 'A decision (decision) is leave, or left out to ask for access.']);
        }

        $parameters = $interaction['context']['parameters'];
        $this->accessRequestForm->ask($request, $accessRequests, (string) $interaction['user'], $parameters['client_id'] ?? '');

        return $this->urls->route('lanyard.authorize', $parameters);
    }

    /** @param  array<string, mixed>  $body */
    private function json(array $body): JsonResponse
    {
        return $this->responses->json($body, 200, ['Cache-Control' => 'no-store']);
    }
}
