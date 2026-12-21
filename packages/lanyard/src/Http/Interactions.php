<?php

namespace Lanyard\Http;

use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Lanyard\Exceptions\UnsafeInteractionsFrontend;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lanyard's browser pages (consent, no access, the logout question and
 * errors) shown by a frontend of the host's own, at the same-origin path
 * lanyard.interactions.frontend, instead of Lanyard's views. What a page
 * shows waits in the person's session under a handle of 32 random bytes,
 * with what answering it needs (the authorize request's parameters, the
 * validated way back), and the browser goes to {frontend}/{kind}?handle=…
 * (303). The frontend reads the page's data and sends the person's answer
 * through InteractionController. A handle is bound to its session, to the
 * person signed in when it was made (or to nobody), and to its kind; the
 * latest ten are kept, each for ten minutes on the clock.
 *
 * @phpstan-type Interaction array{kind: string, user: string|null, at: int, page: array<string, mixed>, context: array<string, mixed>}
 */
final readonly class Interactions
{
    public const string CONSENT = 'consent';

    public const string NO_ACCESS = 'no-access';

    public const string LOGOUT = 'logout';

    public const string ERROR = 'error';

    /** The kinds whose page takes an answer: an error only shows its reason. */
    public const array ANSWERED = [self::CONSENT, self::NO_ACCESS, self::LOGOUT];

    /** Where the session keeps them, by handle. */
    private const string SESSION_KEY = 'lanyard.interactions';

    /** How long a handle works, in seconds. */
    private const int TTL = 600;

    /** How many the session keeps at most: the latest. */
    private const int MOST = 10;

    public function __construct(private Factory $auth, private Repository $config, private ClockInterface $clock, private Redirector $redirector) {}

    /**
     * The frontend's path, without a trailing slash, or null for Lanyard's
     * own pages. Anything but a path starting with a single / and carrying
     * no query is refused, so a handle never leaves this site.
     *
     * @throws UnsafeInteractionsFrontend
     */
    public static function frontendPath(mixed $configured): ?string
    {
        if ($configured === null) {
            return null;
        }

        if (! is_string($configured) || preg_match('~^/(?!/)[^\x00-\x20\x7F\\\\?#]*$~D', $configured) !== 1) {
            throw UnsafeInteractionsFrontend::for($configured);
        }

        return rtrim($configured, '/');
    }

    /**
     * A client as the pages name it: its name, and the host of its metadata
     * document when that is its ID (Client::metadataDocumentHost()).
     *
     * @return array{name: string, host: string|null}
     */
    public static function clientAsShown(Client $client): array
    {
        return ['name' => $client->name, 'host' => $client->metadataDocumentHost()];
    }

    public function haveAFrontend(): bool
    {
        return $this->frontend() !== null;
    }

    /**
     * Keeps a page for the frontend and sends the browser there.
     *
     * @param  array<string, mixed>  $page  what the page shows, which the frontend reads
     * @param  array<string, mixed>  $context  what answering it needs, which never leaves the session
     */
    public function hand(Request $request, string $kind, array $page, array $context = [], int $status = 200): RedirectResponse
    {
        $handle = Base64Url::encode(random_bytes(32));
        $now = $this->clock->now()->getTimestamp();

        $interactions = array_filter($this->all($request), fn (array $interaction) => ! $this->hasExpired($interaction, $now));
        $interactions[$handle] = ['kind' => $kind, 'user' => $this->userId(), 'at' => $now, 'page' => ['status' => $status, ...$page], 'context' => $context];

        $request->session()->put(self::SESSION_KEY, array_slice($interactions, -self::MOST, preserve_keys: true));

        return $this->redirector->to("{$this->frontend()}/{$kind}?".http_build_query(['handle' => $handle]), 303);
    }

    /**
     * The interaction behind a handle, for its own kind and the person it
     * was made for.
     *
     * @return Interaction
     *
     * @throws NotFoundHttpException for any other handle: another session's, another person's or kind's, an expired or a used one
     */
    public function find(Request $request, string $kind, string $handle): array
    {
        $interaction = $this->all($request)[$handle] ?? null;

        if ($interaction === null || $interaction['kind'] !== $kind || $interaction['user'] !== $this->userId() || $this->hasExpired($interaction, $this->clock->now()->getTimestamp())) {
            throw new NotFoundHttpException;
        }

        return $interaction;
    }

    /** The handle works no more: its page was answered. */
    public function forget(Request $request, string $handle): void
    {
        $request->session()->put(self::SESSION_KEY, array_diff_key($this->all($request), [$handle => true]));
    }

    /** @return array<string, Interaction> */
    private function all(Request $request): array
    {
        /** @var array<string, Interaction> */
        return (array) $request->session()->get(self::SESSION_KEY);
    }

    /** @param  Interaction  $interaction */
    private function hasExpired(array $interaction, int $now): bool
    {
        return $interaction['at'] < $now - self::TTL;
    }

    private function frontend(): ?string
    {
        return self::frontendPath($this->config->get('lanyard.interactions.frontend'));
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard($this->config->get('lanyard.guard'))->id();

        return $id === null ? null : (string) $id;
    }
}
