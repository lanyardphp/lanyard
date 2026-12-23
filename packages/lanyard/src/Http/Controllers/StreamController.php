<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\Clients;
use Lanyard\Exceptions\MayNoLongerManageStream;
use Lanyard\Http\BearerToken;
use Lanyard\Http\Responses\BearerChallenge;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Signing\Tokens;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * SSF 1.0's stream management API (section 8.1) and poll delivery (RFC
 * 8936) for the calling client's own stream, with a client credentials
 * token: ssf.read to read or poll it, ssf.manage to change or verify it,
 * which the route's AuthenticateClientToken checks.
 * Any other stream is answered as one that doesn't exist (404). One stream
 * per client, so a second create is 409. Update and replace aren't offered
 * (405), as the CAEP interoperability profile leaves them out.
 *
 * @internal
 */
final readonly class StreamController
{
    /** Verification events a stream may ask for per minute, past which it's answered 429 (SSF 1.0 section 8.1.4.2). */
    private const int VERIFICATIONS_PER_MINUTE = 10;

    public function __construct(
        private BearerToken $bearerTokens,
        private Clients $clients,
        private Streams $streams,
        private Tokens $tokens,
        private Validation $validation,
        private ResponseFactory $responses,
        private SecurityEvents $events,
        private SsfDeliveries $deliveries,
        private RateLimiter $limiter,
        private UrlGenerator $urls,
    ) {}

    /** GET: the stream stream_id names, or without one a list of the client's streams (8.1.1.2). */
    public function read(Request $request): JsonResponse
    {
        $client = $this->client($request);

        if (! $request->query->has('stream_id')) {
            $stream = $this->streams->of($client);

            return $this->json($stream === null ? [] : [$this->configuration($stream)]);
        }

        return $this->json($this->configuration($this->named($request, $client)));
    }

    /** POST: a stream for the client (8.1.1.1); without a delivery method, poll. */
    public function create(Request $request): JsonResponse|SymfonyResponse
    {
        $client = $this->client($request);

        $body = json_decode($request->getContent(), true);

        if (! is_array($body) || $body !== [] && array_is_list($body)) {
            return self::error(400, 'invalid_request', 'The body is a JSON object.');
        }

        $validator = $this->validation->make($body, [
            'delivery' => ['array'],
            'delivery.method' => ['required_with:delivery', 'string'],
            'delivery.endpoint_url' => ['string'],
            'delivery.authorization_header' => ['string', 'filled', 'max:4096'],
            'events_requested' => ['array', 'list'],
            'events_requested.*' => ['string'],
        ]);

        if ($validator->fails()) {
            return self::error(400, 'invalid_request', $validator->errors()->first());
        }

        /** @var array{delivery?: array{method?: string, endpoint_url?: string, authorization_header?: string}, events_requested?: list<string>} $body */
        $body = $validator->validated();

        try {
            $stream = $this->streams->create(
                $client,
                $body['delivery']['method'] ?? Stream::POLL,
                $body['delivery']['endpoint_url'] ?? null,
                $body['delivery']['authorization_header'] ?? null,
                $body['events_requested'] ?? [],
                $this->bearerTokens->of($request),
            );
        } catch (ValidationException $refusal) {
            return self::error(400, 'invalid_request', $refusal->validator->errors()->first());
        } catch (MayNoLongerManageStream) {
            // The client's registration changed while it asked (Streams::create()).
            return BearerChallenge::unauthenticated($request, $this->tokens->issuer());
        }

        return $stream === null
            ? self::error(409, 'conflict', 'This client has a stream already, and may have only one.')
            : $this->json($this->configuration($stream), 201);
    }

    /** DELETE: the stream stream_id names (8.1.1.5). */
    public function delete(Request $request): Response
    {
        $client = $this->client($request);
        $this->named($request, $client);
        $this->streams->remove($client);

        return $this->responses->noContent();
    }

    /** GET: the status of the stream stream_id names (8.1.2.1). */
    public function status(Request $request): JsonResponse
    {
        $stream = $this->named($request, $this->client($request));

        return $this->json(array_filter(['stream_id' => $stream->id, 'status' => $stream->status, 'reason' => $stream->status_reason], fn (?string $value) => $value !== null));
    }

    /**
     * POST: a verification event on the stream stream_id names (8.1.4.2),
     * echoing the state given, at most VERIFICATIONS_PER_MINUTE a client.
     */
    public function verify(Request $request): Response|JsonResponse
    {
        $stream = $this->named($request, $this->client($request));

        $state = $request->input('state');

        if ($state !== null && (! is_string($state) || mb_strlen($state) > 1024)) {
            return self::error(400, 'invalid_request', 'The state is a string of at most 1024 characters.');
        }

        // Per client, not per stream: a receiver gets a new stream ID each
        // time it deletes and recreates its stream (it has at most one).
        $key = "lanyard_ssf_verify:{$stream->client_id}";

        // Counted first, then compared, so a burst in parallel can't pass
        // one check before any of it is counted.
        if ($this->limiter->hit($key, 60) > self::VERIFICATIONS_PER_MINUTE) {
            return self::error(429, 'too_many_requests', 'Too many verification requests: ask again later.')
                ->header('Retry-After', (string) $this->limiter->availableIn($key));
        }

        $this->events->verificationRequested($stream, $state);

        return $this->responses->noContent();
    }

    /**
     * POST: the stream's SETs (RFC 8936 section 2.4), after acknowledging
     * (ack) and refusing (setErrs) those it names; up to maxEvents at once,
     * always answered at once (returnImmediately is taken, never long
     * polling). Only a poll stream is polled.
     */
    public function poll(Request $request): JsonResponse
    {
        $stream = $this->streams->of($this->client($request));

        if ($stream === null || $stream->delivery_method !== Stream::POLL) {
            return self::error(404, 'not_found', 'This client has no stream to poll.');
        }

        $body = $request->getContent() === '' ? [] : json_decode($request->getContent(), true);

        if (! is_array($body) || $body !== [] && array_is_list($body)) {
            return self::error(400, 'invalid_request', 'The body is a JSON object.');
        }

        $validator = $this->validation->make($body, [
            'maxEvents' => ['integer', 'min:0'],
            'returnImmediately' => ['boolean'],
            'ack' => ['array', 'list'],
            'ack.*' => ['string'],
            'setErrs' => ['array'],
            'setErrs.*' => ['array'],
            'setErrs.*.err' => ['required', 'string'],
            'setErrs.*.description' => ['string'],
        ]);

        if ($validator->fails()) {
            return self::error(400, 'invalid_request', $validator->errors()->first());
        }

        /** @var array{maxEvents?: int, ack?: list<string>, setErrs?: array<array-key, array{err: string, description?: string}>} $body */
        $body = $validator->validated();

        [$sets, $more] = $this->deliveries->poll($stream, $body['ack'] ?? [], $body['setErrs'] ?? [], min((int) ($body['maxEvents'] ?? SsfDeliveries::MAX_EVENTS), SsfDeliveries::MAX_EVENTS));

        return $this->json(['sets' => (object) $sets, 'moreAvailable' => $more]);
    }

    /** The calling client: the route's AuthenticateClientToken has checked its token. */
    private function client(Request $request): Client
    {
        return $this->clients->find($this->bearerTokens->of($request)->client_id ?? '') ?? throw new HttpException(401);
    }

    /**
     * The client's own stream, when the request names it by stream_id.
     *
     * @throws HttpResponseException 400 without a stream_id, 404 for any stream but the client's
     */
    private function named(Request $request, Client $client): Stream
    {
        $id = $request->input('stream_id');

        if (! is_string($id) || $id === '') {
            throw new HttpResponseException(self::error(400, 'invalid_request', 'Name the stream (stream_id).'));
        }

        $stream = $this->streams->of($client);

        if ($stream === null || $stream->id !== $id) {
            throw new HttpResponseException(self::error(404, 'not_found', 'This client has no stream with that ID.'));
        }

        return $stream;
    }

    /**
     * The stream's configuration (8.1.1): never its authorization header,
     * which only the receiver gave and only its pushes carry.
     *
     * @return array<string, mixed>
     */
    private function configuration(Stream $stream): array
    {
        return [
            'stream_id' => $stream->id,
            'iss' => $this->tokens->issuer(),
            'aud' => $stream->client_id,
            'delivery' => ['method' => $stream->delivery_method, 'endpoint_url' => $stream->endpoint_url ?? $this->pollUrl()],
            'events_supported' => Streams::EVENTS,
            'events_requested' => $stream->events_requested,
            'events_delivered' => $stream->events_delivered,
        ];
    }

    /** Where a poll stream is polled (SSF 1.0 section 8.1.1.1: the transmitter names it), on the issuer's scheme and host, as discovery's endpoints are. */
    private function pollUrl(): string
    {
        return preg_replace('#^(https?://[^/]+).*$#', '$1', $this->tokens->issuer()).$this->urls->route('lanyard.ssf.poll', absolute: false);
    }

    /** @param  array<mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return $this->responses->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    private static function error(int $status, string $error, string $description): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }
}
