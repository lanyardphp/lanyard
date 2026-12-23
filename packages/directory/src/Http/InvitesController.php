<?php

namespace Lanyard\Directory\Http;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Lanyard\Access\Access;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\People;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Directory\Jobs\SendDirectoryInvite;
use Lanyard\Http\BearerToken;
use Lanyard\Models\Client;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * POST {api}/invites {email, invite_url}: always 202, whether or not the
 * address has an account and whether or not it's sent, so it tells the
 * client nothing about who has an account or access. It goes only to
 * someone who could sign in to the client: an account holder who may use
 * it, or an address without an account when the client is open to
 * everyone. Nothing that depends on the address runs before the answer:
 * whose it is, whether they could sign in, the email (SendDirectoryInvite)
 * and the announcement (DirectoryCalled) all come after the response. The
 * link may only point at the client's own redirect origins.
 *
 * @internal
 */
final readonly class InvitesController
{
    public function __construct(
        private BearerToken $tokens,
        private Clients $clients,
        private Access $access,
        private People $people,
        private Validation $validation,
        private RateLimiter $limiter,
        private Repository $config,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request, DeferredCallbackCollection $deferred, Bus $bus, Events $events): JsonResponse
    {
        // The route's AuthenticateClientToken has checked the token.
        $client = $this->clients->find($this->tokens->of($request)->client_id ?? '') ?? throw new HttpException(401);

        $validator = $this->validation->make($request->all(), [
            'email' => ['bail', 'required', 'string', 'email:strict', 'max:254'],
            'invite_url' => ['bail', 'required', 'string', 'url:http,https', 'max:2048', new OwnOrigin($client)],
        ]);

        if ($validator->fails()) {
            return Problem::invalid($validator);
        }

        /** @var array{email: string, invite_url: string} $invite */
        $invite = $validator->validated();
        $email = mb_strtolower($invite['email']);

        // Nobody gets more than a few invitations an hour from one app,
        // however many of its users send them. Still 202 when held back.
        $withinLimit = $this->limiter->attempt(
            'lanyard-directory-invite-to|'.hash('sha256', $client->id.'|'.$email),
            (int) $this->config->get('lanyard-directory.invites_per_recipient_per_hour'),
            fn () => true,
            3600,
        ) === true;

        // After the response, per request (under Octane too).
        $deferred[] = new DeferredCallback(fn () => $this->send($client, $email, $invite['invite_url'], $withinLimit, $bus, $events));

        return $this->responses->json(['status' => 'accepted'], 202, ['Cache-Control' => 'no-store']);
    }

    /** Sends the invite if the address could sign in to the client, and announces it with the account it belongs to, sent or not. */
    private function send(Client $client, string $email, string $inviteUrl, bool $withinLimit, Bus $bus, Events $events): void
    {
        $person = $this->people->findByLogin($email);
        $userId = $person === null ? null : (string) $person->getAuthIdentifier();
        $sent = $withinLimit && $this->couldSignIn($userId, $client);

        if ($sent) {
            $bus->dispatch(new SendDirectoryInvite($client->id, $email, $inviteUrl));
        }

        $events->dispatch(new DirectoryCalled($client->id, $client->name, 'invite', ['email' => $email, 'sent' => $sent], $userId));
    }

    /** An account holder who may use the client, or someone without an account yet when it's open to everyone (a new account has no group). */
    private function couldSignIn(?string $userId, Client $client): bool
    {
        return $userId === null
            ? $this->access->isOpenToEveryone($client)
            : $this->access->mayUse($userId, $client);
    }
}
