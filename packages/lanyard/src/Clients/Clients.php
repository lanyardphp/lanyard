<?php

namespace Lanyard\Clients;

use Carbon\CarbonInterval;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\RoleScope;
use Lanyard\Claims\MappedClaims;
use Lanyard\Events\ProviderChanged;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\OAuth\Revocations;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * The relying parties: found for every request that names one, and
 * registered by an admin (lanyard:client, a seeder, a setup script). A
 * client is confidential unless registered public.
 */
class Clients
{
    /** @internal the container builds it */
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ClockInterface $clock,
        private readonly Hasher $hasher,
        private readonly Tables $tables,
        private readonly ClientRegistrations $registrations,
        private readonly Dispatcher $events,
        private readonly MappedClaims $mappedClaims,
        private readonly Assignments $assignments,
        private readonly AccessRequests $accessRequests,
        private readonly Revocations $revocations,
        private readonly Resources $resources,
        private readonly MetadataDocuments $metadataDocuments,
        private readonly Streams $streams,
        private readonly MetadataDocumentFetches $fetches,
        private readonly ClaimGroups $claimGroups,
        private readonly RaisedMinimums $minimums,
        private readonly SecurityEvents $securityEvents,
        private readonly AdminRoles $adminRoles,
    ) {}

    /**
     * Every client stored, by name, retired ones and those known by a
     * metadata document included, or only those of one kind: for an admin
     * to look through, never to sign anyone in (find()).
     *
     * @return Collection<int, Client>
     */
    public function all(?ClientKind $kind = null): Collection
    {
        return Client::query()->when($kind, fn ($clients, ClientKind $kind) => $kind->narrow($clients))->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The client with this ID, unless it's revoked: one an operator
     * registered, or one known by its metadata document (fromMetadataDocument()).
     * For a caller that has authenticated, or runs outside a request; one
     * that hasn't asks findFor().
     */
    public function find(string $id): ?Client
    {
        return $this->resolve($id, withinLimit: fn () => true);
    }

    /**
     * The client a request that hasn't authenticated names, as find()
     * finds it, except that a metadata document it makes the IdP fetch
     * counts against its address (MetadataDocumentFetches), and past that
     * limit nothing is fetched: null, as for a fetch that fails.
     */
    public function findFor(Request $request, string $id): ?Client
    {
        return $this->resolve($id, withinLimit: fn () => $this->fetches->take($request->ip()));
    }

    /**
     * @param  callable(): bool  $withinLimit  asked just before a metadata document would be fetched: whether the fetch is within the caller's limit, counting it (findFor()), or always (find())
     */
    private function resolve(string $id, callable $withinLimit): ?Client
    {
        $client = Client::query()->whereKey($id)->first();

        if ($client === null || $client->metadata_document) {
            return $this->fromMetadataDocument($id, $client, $withinLimit);
        }

        return $client->revoked ? null : $client;
    }

    /**
     * Whether find() would fetch the client's metadata document now: an
     * allowed URL that isn't stored, or whose document's lifetime has run
     * out. What findFor() counts, and ThrottleMetadataDocumentFetches
     * checks the address's limit for at the browser endpoints.
     */
    public function fetchesOnFind(string $id): bool
    {
        if (! $this->metadataDocuments->allows($id)) {
            return false;
        }

        $stored = Client::query()->whereKey($id)->first();

        return $stored === null || ($stored->metadata_document && $this->mayFetch($id, $stored) && ! $this->isKept($stored));
    }

    /**
     * The client with this ID as stored, unless it's revoked, never fetched:
     * what a request can tell before a rate limit applies. A metadata
     * document's row is returned whether or not its lifetime has run out.
     */
    public function stored(string $id): ?Client
    {
        $client = Client::query()->whereKey($id)->first();

        return $client === null || $client->revoked || $client->id !== $id ? null : $client;
    }

    /** Whether the secret proves the client is who it says, on the clock its previous secret's window was set on. */
    public function authenticates(Client $client, #[SensitiveParameter] string $secret): bool
    {
        return $client->acceptsSecret($this->hasher, $this->clock, $secret);
    }

    /**
     * Register a client, or update the one with its ID, secret included, once
     * the registration holds up (ClientRegistrations::check()). Who may use
     * it, whether others may ask to, its minimum level, its mapped claims and
     * its initiate login URI stay as they were unless the registration says
     * (access, requestable, minAcr, claimMap, initiateLoginUri), and a
     * registered client's change through the calls that change each on its
     * own, in the same transaction: closing it signs out whoever loses
     * access, and each change says so (AccessChanged). A new client admits
     * only those assigned to it, nobody may ask, and it has no minimum level,
     * mapped claims or initiate login URI of its own. Its resources are
     * replaced when the registration lists them (Resources::set()), and a
     * new client has none otherwise, nor does one registered again as public. Its sector can't change once someone
     * has signed in to it: everyone the client knows would become someone
     * else to it. A retired client's ID is refused: it never comes back
     * (retire()). What its own client credentials did under a registration
     * that no longer holds goes in the same transaction
     * (narrowClientCredentials()): its client credentials tokens, and a
     * stream it made with one.
     *
     * ponytail: checked, then saved; an admin changing the sector at the very
     * moment of the client's first sign in isn't handled. A conditional
     * update against the grants if admin tooling ever makes that likely.
     *
     * @param  string|null  $actorId  who registered it: a person's ID, or null for an operator or the host's code; each change it makes names them too
     *
     * @throws ValidationException
     */
    public function register(ClientRegistration $registration, ?string $actorId = null): Client
    {
        return $this->registerWithOutcome($registration, $actorId)->client;
    }

    /**
     * register(), saying as well whether the client's stream was removed
     * (narrowClientCredentials()), for an operator to be told.
     *
     * @param  string|null  $actorId  as register()'s
     *
     * @throws ValidationException
     */
    public function registerWithOutcome(ClientRegistration $registration, ?string $actorId = null): RegistrationOutcome
    {
        $this->registrations->check($registration);

        return $this->db->transaction(function () use ($registration, $actorId) {
            // Locked before anything is read, as a removal locks its client
            // (Client's lockedForUpdate()), since closing the client signs
            // out whoever loses access.
            return $this->store($registration, Client::query()->lockedForUpdate($registration->id)->first(), actorId: $actorId);
        });
    }

    /**
     * The one way a client's row is written, in the caller's transaction:
     * an operator's registration, checked (register()), which says so
     * (ProviderChanged), or a metadata document's, which MetadataDocuments
     * checked (fromMetadataDocument()), with the columns only such a client
     * has.
     *
     * @param  Client|null  $locked  the client's row as the caller locked it for update (Client's lockedForUpdate()), or null for a new client. Locked, so a client credentials token being minted or a stream being made under the registration as it was (which read it with a shared lock: AccessTokenRepository, Streams::create()) either commits first, and is revoked or removed below, or waits and finds the registration changed.
     * @param  array<string, mixed>  $document  a metadata document client's own columns; none for an operator's registration
     * @param  string|null  $actorId  who registered it, for an operator's registration
     *
     * @throws ValidationException
     */
    private function store(ClientRegistration $registration, ?Client $locked, array $document = [], ?string $actorId = null): RegistrationOutcome
    {
        if ($locked?->revoked) {
            throw ValidationException::withMessages(['id' => "\"{$locked->name}\" was retired, and a retired client never comes back: register a new one, with a new ID (id)."]);
        }

        $client = $locked ?? (new Client)->forceFill(['id' => $registration->id]);
        $registered = $client->exists;
        $before = clone $client;
        // One instant for both sides, so a previous secret whose window closes
        // in between doesn't count as stopped by the registration.
        $now = $this->clock->now();

        if ($registered && $client->sector !== $registration->sector && $this->db->table($this->tables->name('grants'))->where('client_id', $client->id)->exists()) {
            throw ValidationException::withMessages(['sector' => 'The sector can\'t change once someone has signed in to the client.']);
        }

        $client->forceFill([
            'name' => $registration->name,
            ...$this->secrets($client, $registration->secret, $registration->keepPreviousSecretFor),
            'redirect_uris' => $registration->redirectUris,
            'post_logout_redirect_uris' => $registration->postLogoutRedirectUris,
            'backchannel_logout_uri' => $registration->backchannelLogoutUri,
            'grant_types' => [...$registration->grantTypes(), ...($registered && $client->handlesGrant('refresh_token') ? ['refresh_token'] : [])],
            'scopes' => $registration->scopes,
            'sector' => $registration->sector,
            'require_pkce' => ! $registration->pkceOptional,
            'revoked' => false,
            ...($registered ? [] : self::settingsOfANewClient($registration)),
            ...$document,
        ]);
        $secretChanged = $registered && $client->isDirty('secret');
        $client->save();

        if ($document === []) {
            $this->events->dispatch(new ProviderChanged(ProviderChanged::CLIENT_REGISTERED, $client->id, $actorId, [
                'name' => $client->name,
                'created' => ! $registered,
                'secret_changed' => $secretChanged,
            ]));
        }

        $streamRemoved = false;

        if ($registered) {
            $secretStopped = array_diff($before->workingSecrets($now), $client->workingSecrets($now)) !== [];
            $streamRemoved = $this->narrowClientCredentials($client, $before, $secretStopped, $actorId);
            $this->changeSettings($client, $registration, $actorId);
        }

        if ($registration->resources !== null) {
            $this->resources->set($client, $registration->resources, $actorId);
        } elseif ($before->secret !== null && ! $client->confidential()) {
            // A public client owns none (Resources::set()), so one that was confidential gives up its own.
            $this->resources->set($client, [], $actorId);
        }

        return new RegistrationOutcome($client, $streamRemoved);
    }

    /**
     * The least level anyone signs in to the client at, one the host
     * declares, or null for none of its own. It applies from each person's
     * next authorization there: nobody is signed out.
     *
     * @param  string|null  $actorId  who made the change: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException when the host doesn't declare the level
     */
    public function setMinimumAcr(Client $client, ?string $acr, ?string $actorId): void
    {
        if ($acr !== null) {
            $this->registrations->checkMinimumAcr($acr);
        }

        if ($client->min_acr === $acr) {
            return;
        }

        $client->forceFill(['min_acr' => $acr])->save();
        $this->events->dispatch(new AccessChanged(AccessChanged::CLIENT_MINIMUM_SET, null, $actorId, ['client_id' => $client->id, 'min_acr' => $acr]));
    }

    /**
     * Map claims of the client's own to paths on the host's user model
     * (MappedClaims), released with the profile scope from each person's
     * next sign in or userinfo call, or unmap them with a null path. Its
     * other mappings stay as they are.
     *
     * @param  array<string, string|null>  $paths  claim name => path, or null to unmap it
     * @param  string|null  $actorId  who made the change: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException when a name or a path is refused
     */
    public function mapClaims(Client $client, array $paths, ?string $actorId): void
    {
        $this->mappedClaims->check(array_filter($paths, fn (?string $path) => $path !== null));

        $map = $client->claim_map ?? [];
        $changed = array_filter($paths, fn (?string $path, string $name) => ($map[$name] ?? null) !== $path, ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return;
        }

        $client->forceFill(['claim_map' => array_filter([...$map, ...$changed], fn (?string $path) => $path !== null)])->save();

        foreach ($changed as $name => $path) {
            $this->events->dispatch(new AccessChanged(AccessChanged::CLIENT_CLAIM_MAPPED, null, $actorId, ['client_id' => $client->id, 'claim' => $name, 'path' => $path]));
        }
    }

    /**
     * Where the launcher sends someone to sign in to the client (OIDC Core
     * 4), on the origin of one of its redirect URIs, or null for nowhere, so
     * the launcher doesn't link to it.
     *
     * @param  string|null  $actorId  who set it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException when the URI doesn't hold up (ClientRegistrations::checkInitiateLoginUri())
     */
    public function setInitiateLoginUri(Client $client, ?string $uri, ?string $actorId = null): void
    {
        if ($uri !== null) {
            $this->registrations->checkInitiateLoginUri($uri, $client->redirect_uris);
        }

        $this->saveSetting($client, 'initiate_login_uri', $uri, $actorId);
    }

    /**
     * Whether the client gets a refresh token with each code it redeems
     * (the refresh_token grant), which registering it again keeps. Turned
     * off, the refresh tokens it holds are revoked, so none works again if
     * it's turned back on. A metadata document's client gets them while
     * its document lists the grant, which no operator changes.
     *
     * @param  string|null  $actorId  who set it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException for a client known by its metadata document
     */
    public function setRefreshTokens(Client $client, bool $enabled, ?string $actorId = null): void
    {
        if ($client->metadata_document) {
            throw ValidationException::withMessages(['refresh_tokens' => "\"{$client->name}\" is known by its metadata document, whose grant_types say whether it gets refresh tokens."]);
        }

        $had = $client->handlesGrant('refresh_token');
        $this->grantRefreshTokens($client, $enabled);

        if ($had !== $enabled) {
            $this->events->dispatch(new ProviderChanged(ProviderChanged::CLIENT_SETTINGS_CHANGED, $client->id, $actorId, ['refresh_tokens' => $enabled]));
        }
    }

    /** setRefreshTokens(), for any client: a metadata document's as its document says (fromMetadataDocument()). */
    private function grantRefreshTokens(Client $client, bool $enabled): void
    {
        $others = array_values(array_diff($client->grant_types, ['refresh_token']));

        $client->forceFill(['grant_types' => $enabled ? [...$others, 'refresh_token'] : $others])->save();

        if (! $enabled) {
            $this->revocations->refreshTokensAt($client);
        }
    }

    /**
     * Whether people sign in to the client without being asked to consent
     * (first party, as a new client is) or are asked before it gets
     * anything (third party; Lanyard\Consent\Consents). A metadata
     * document's client is always third party.
     *
     * @param  string|null  $actorId  who set it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException for a client known by its metadata document
     */
    public function setFirstParty(Client $client, bool $firstParty, ?string $actorId = null): void
    {
        if ($client->metadata_document) {
            throw ValidationException::withMessages(['first_party' => "\"{$client->name}\" is known by its metadata document, so it is always third party: each person is asked to consent."]);
        }

        $this->saveSetting($client, 'first_party', $firstParty, $actorId);
    }

    /** One column of the client's, saved and said to have changed only when it did. */
    private function saveSetting(Client $client, string $setting, string|bool|null $value, ?string $actorId): void
    {
        $client->forceFill([$setting => $value]);

        if ($client->isDirty($setting)) {
            $client->save();
            $this->events->dispatch(new ProviderChanged(ProviderChanged::CLIENT_SETTINGS_CHANGED, $client->id, $actorId, [$setting => $value]));
        }
    }

    /**
     * A client whose ID is the URL of its metadata document, and the only
     * caller that stores their rows, which nothing else changes but an
     * operator's settings: its stored row while the document's lifetime lasts,
     * else the document fetched again (MetadataDocuments), stored as an
     * operator's public client is (store()), third party, open to everyone (at
     * first: an operator may close it), in the sector of its own URL, with
     * openid and the resource scopes (it has to name a resource at authorize),
     * and with refresh tokens while its document lists the grant
     * (grantRefreshTokens(), so dropping it revokes them; no operator sets
     * either). Null while the feature is off or its host isn't allowed, once it
     * is revoked, when the fetch fails, which the next call tries again, and
     * when the fetch isn't within the caller's limit (the address findFor()
     * counts it against is over). An ID that matches a stored one only
     * without regard to case (MySQL's collation) isn't that client.
     *
     * @param  callable(): bool  $withinLimit  see resolve()
     */
    private function fromMetadataDocument(string $id, ?Client $stored, callable $withinLimit): ?Client
    {
        if (! $this->mayFetch($id, $stored)) {
            return null;
        }

        if ($this->isKept($stored)) {
            return $stored;
        }

        if (! $withinLimit()) {
            return null;
        }

        $document = $this->metadataDocuments->fetch($id);

        if ($document === null) {
            return null;
        }

        $registration = new ClientRegistration(
            name: $document['name'],
            redirectUris: $document['redirect_uris'],
            postLogoutRedirectUris: [],
            backchannelLogoutUri: null,
            scopes: ['openid', ...array_keys(Resources::SCOPES)],
            clientCredentials: false,
            sector: null,
            pkceOptional: false,
            id: $id,
            secret: null,
            keepPreviousSecretFor: null,
            access: $stored === null ? ClientAccess::Everyone : null,
            requestable: null,
            minAcr: null,
            claimMap: null,
            initiateLoginUri: null,
            public: true,
        );

        try {
            return $this->db->transaction(function () use ($registration, $document) {
                $client = $this->store($registration, Client::query()->lockedForUpdate($registration->id)->first(), [
                    'metadata_document' => true,
                    'metadata_document_fetched_at' => $document['metadata_document_fetched_at'],
                    'metadata_document_expires_at' => $document['metadata_document_expires_at'],
                    'first_party' => false,
                ])->client;
                $this->grantRefreshTokens($client, in_array('refresh_token', $document['grant_types'], true));

                return $client;
            });
        } catch (UniqueConstraintViolationException) {
            // Another request stored it first, from the same document.
            return Client::query()->whereKey($id)->where('metadata_document', true)->first();
        } catch (ValidationException) {
            // Retired while its document was fetched (store()).
            return null;
        }
    }

    /** An allowed URL whose row, if any, isn't revoked and has this very ID (MySQL's collation ignores case). */
    private function mayFetch(string $id, ?Client $stored): bool
    {
        return $this->metadataDocuments->allows($id) && $stored?->revoked !== true && ($stored === null || $stored->id === $id);
    }

    /** Whether the stored document is still within its lifetime. */
    private function isKept(?Client $stored): bool
    {
        return $stored?->metadata_document_expires_at?->isAfter($this->clock->now()) === true;
    }

    /** @return array<string, mixed> the settings a new client starts with: the registration's, or the defaults */
    private static function settingsOfANewClient(ClientRegistration $registration): array
    {
        return [
            'access' => $registration->access ?? ClientAccess::Assigned,
            'requestable' => $registration->requestable ?? false,
            'min_acr' => $registration->minAcr,
            'claim_map' => $registration->claimMap,
            'initiate_login_uri' => $registration->initiateLoginUri,
        ];
    }

    /**
     * Change the client's settings, each one given replacing its own and the
     * rest staying as they are, in one transaction that locks the client
     * before it reads anything, so a refused one changes none and whoever
     * access or $applyNow signs out is judged on what it now holds. Each
     * through the call that changes it on its own, as the commands change
     * them, saying so with $actorId: whether those it doesn't admit may ask
     * (requestable; AccessRequests::setRequestable()), its minimum level
     * (min_acr, null for none; setMinimumAcr()), claims mapped or unmapped
     * (claims; mapClaims()), the groups its groups claim may name
     * (claim_groups, none for those assigned to it; ClaimGroups::set()),
     * where the launcher opens it (initiate_login_uri, null for nowhere),
     * refresh tokens (refresh_tokens), an operator's stream for it (stream:
     * the delivery method and, to push, the endpoint URL) or none (stream
     * null; Streams), how the stream names people (subject_format), the
     * resources it owns (resources; Resources::set()), whether people
     * consent (first_party), and last who may use it (access: everyone,
     * assigned, or exactly these groups, keeping the people assigned;
     * Assignments). Then, with $applyNow, which needs it to end up with a
     * minimum level of its own, minimum_applied (AccessChanged) and everyone
     * signed in to it signed out of it to meet that level at once
     * (RaisedMinimums).
     *
     * @param  array{requestable?: bool, min_acr?: string|null, claims?: array<string, string|null>, claim_groups?: list<string>, initiate_login_uri?: string|null, refresh_tokens?: bool, stream?: array{delivery_method: string, endpoint_url?: string|null}|null, subject_format?: string, resources?: list<string>, first_party?: bool, access?: ClientAccess|list<string>}  $settings
     * @param  string|null  $actorId  who changed them: a person's ID, or null for an operator or the host's code
     * @return array{losing: list<string>, signed_out: array<string, int>} the people signed in to it who lost access, each signed out of it; and with $applyNow how many were signed out of it, by its ID
     *
     * @throws ValidationException for a retired client, a setting refused, or $applyNow without a minimum (min_acr)
     */
    public function applySettings(Client $client, array $settings, bool $applyNow = false, ?string $actorId = null): array
    {
        $changes = function () use ($client, $settings, $applyNow, $actorId): array {
            $locked = Client::query()->lockedForUpdate($client->id)->firstOrFail();
            $client->setRawAttributes($locked->getAttributes(), true);

            if ($locked->revoked) {
                throw ValidationException::withMessages(['client' => "\"{$locked->name}\" is retired: its settings and who may use it never change again (client)."]);
            }

            if (array_key_exists('requestable', $settings)) {
                $this->accessRequests->setRequestable($client, $settings['requestable'], $actorId);
            }

            if (array_key_exists('min_acr', $settings)) {
                $this->setMinimumAcr($client, $settings['min_acr'], $actorId);
            }

            if ($applyNow && $client->min_acr === null) {
                throw ValidationException::withMessages(['min_acr' => "\"{$client->name}\" has no minimum level of its own to apply now: give it one first (min_acr)."]);
            }

            if (array_key_exists('claims', $settings)) {
                $this->mapClaims($client, $settings['claims'], $actorId);
            }

            if (array_key_exists('claim_groups', $settings)) {
                $this->claimGroups->set($client, $settings['claim_groups'], $actorId);
            }

            if (array_key_exists('initiate_login_uri', $settings)) {
                $this->setInitiateLoginUri($client, $settings['initiate_login_uri'], $actorId);
            }

            if (array_key_exists('refresh_tokens', $settings)) {
                $this->setRefreshTokens($client, $settings['refresh_tokens'], $actorId);
            }

            $this->applyStream($client, $settings, $actorId);

            if (array_key_exists('resources', $settings)) {
                $this->resources->set($client, $settings['resources'], $actorId);
            }

            if (array_key_exists('first_party', $settings)) {
                $this->setFirstParty($client, $settings['first_party'], $actorId);
            }

            $access = $settings['access'] ?? null;
            $losing = match (true) {
                $access === null => [],
                $access instanceof ClientAccess => $this->assignments->setAccess($client, $access, $actorId),
                default => $this->assignments->replaceGroups($client, $access, $actorId),
            };

            if ($applyNow) {
                $this->events->dispatch(new AccessChanged(AccessChanged::MINIMUM_APPLIED, null, $actorId, ['client_id' => $client->id, 'min_acr' => $client->min_acr]));
            }

            return $losing;
        };

        return $this->db->transaction(function () use ($changes, $client, $applyNow) {
            // A transaction of their own inside this one: what nested
            // transactions dispatch after commit runs in the order they
            // committed, so the changes' rows, minimum_applied last, come
            // ahead of the logout tokens applyAt()'s own transaction owes.
            $losing = $this->db->transaction($changes);

            return ['losing' => $losing, 'signed_out' => $applyNow ? $this->minimums->applyAt($client) : []];
        });
    }

    /**
     * applySettings()'s stream and subject format, neither for a public client.
     *
     * @param  array{stream?: array{delivery_method: string, endpoint_url?: string|null}|null, subject_format?: string}  $settings
     *
     * @throws ValidationException
     */
    private function applyStream(Client $client, array $settings, ?string $actorId): void
    {
        if (! array_key_exists('stream', $settings) && ! array_key_exists('subject_format', $settings)) {
            return;
        }

        $this->streams->checkMayHaveOne($client);

        if (array_key_exists('stream', $settings)) {
            $stream = $settings['stream'];
            $stream === null
                ? $this->streams->remove($client, $actorId)
                : $this->streams->setByOperator($client, $stream['delivery_method'], $stream['endpoint_url'] ?? null, $actorId);
        }

        if (array_key_exists('subject_format', $settings)) {
            $this->streams->setSubjectFormat($client, $settings['subject_format'], $actorId);
        }
    }

    /**
     * The settings the registration gives a registered client
     * (applySettings()). The claim map is replaced: claims the registration
     * leaves out are unmapped.
     *
     * @throws ValidationException
     */
    private function changeSettings(Client $client, ClientRegistration $registration, ?string $actorId): void
    {
        $this->applySettings($client, array_filter([
            'requestable' => $registration->requestable,
            'min_acr' => $registration->minAcr,
            'claims' => $registration->claimMap === null ? null : [...array_map(fn () => null, $client->claim_map ?? []), ...$registration->claimMap],
            'initiate_login_uri' => $registration->initiateLoginUri,
            'access' => $registration->access,
        ], fn (mixed $setting) => $setting !== null), actorId: $actorId);
    }

    /**
     * A registered client's client credentials, once its registration
     * changed. When a secret that worked before no longer does (its secret
     * replaced with no overlap, which is what a leak needs, or taken away: a
     * public client; or a previous secret still in its window replaced or
     * dropped, as rotating again with an overlap does), it no longer has
     * client_credentials, or it lost a scope, the client
     * credentials tokens it holds are revoked: they were minted with that
     * secret, by that grant or with that scope, and the bearer check reads
     * the scopes stored on the token, so one carrying ssf.manage would
     * otherwise make a stream again within its hour. A stream it made itself
     * (Stream::RECEIVER) goes, with the SETs still owed on it
     * (Streams::remove()), when a secret stopped working or it may
     * no longer manage one (client_credentials and ssf.manage): whoever held
     * the old secret chose where it pushes to. A public client keeps no
     * stream at all, an operator's included (Streams::checkMayHaveOne()). A
     * secret replaced with an overlap (routine rotation) keeps both, as does
     * a previous secret replaced once its window had closed. Neither a token
     * nor a stream records which secret it was made with, so a stopped
     * secret takes them all.
     *
     * @param  Client  $before  the client as it was registered before (a clone)
     * @param  bool  $secretStopped  whether a secret it accepted before no longer works
     * @param  string|null  $actorId  who registered it
     * @return bool whether its stream was removed
     */
    private function narrowClientCredentials(Client $client, Client $before, bool $secretStopped, ?string $actorId): bool
    {
        $mayManage = $client->confidential() && $client->handlesGrant('client_credentials') && $client->hasScope('ssf.manage');

        if ($secretStopped || ($before->handlesGrant('client_credentials') && ! $client->handlesGrant('client_credentials')) || array_diff($before->scopes, $client->scopes) !== []) {
            $this->revocations->clientTokensAt($client);
        }

        // Locked: a plain read would see the snapshot MySQL's repeatable read
        // took at the transaction's first read, which may come before the
        // client's lock and miss a stream made while this waited for it.
        $stream = Stream::query()->where('client_id', $client->id)->lockForUpdate()->first();

        if ($stream !== null && (! $client->confidential() || ($stream->created_by === Stream::RECEIVER && ($secretStopped || ! $mayManage)))) {
            $this->streams->remove($client, $actorId);

            return true;
        }

        return false;
    }

    /**
     * A new secret for a confidential client, made here and handed back
     * once: only its hash is stored, and the rest of its registration stays
     * as it is. The one it replaces keeps working for $keepPreviousFor, as
     * a registration's does (up to lanyard.previous_secret_max_hours), or
     * stops at once, in one transaction that locks the client first; a
     * secret that stops takes the client credentials tokens and a stream
     * the client made itself with it (narrowClientCredentials()).
     *
     * @param  string|null  $actorId  who asked for it: a person's ID, or null for an operator or the host's code
     * @return string the new secret, which nobody can read again
     *
     * @throws ValidationException for a client without a secret, a retired one, or an overlap out of bounds
     */
    public function rotateSecret(Client $client, ?CarbonInterval $keepPreviousFor = null, ?string $actorId = null): string
    {
        $this->registrations->checkPreviousSecretWindow($keepPreviousFor);
        $secret = Str::random(48);

        $this->db->transaction(function () use ($client, $keepPreviousFor, $actorId, $secret) {
            $locked = Client::query()->lockedForUpdate($client->id)->firstOrFail();

            if ($locked->revoked || ! $locked->confidential()) {
                throw ValidationException::withMessages(['secret' => $locked->revoked
                    ? "\"{$locked->name}\" is retired: it has no secret to make anew (secret)."
                    : "\"{$locked->name}\" is a public client: it has no secret to make anew (secret)."]);
            }

            $before = clone $locked;
            $now = $this->clock->now();
            $locked->forceFill($this->secrets($locked, $secret, $keepPreviousFor))->save();
            $this->narrowClientCredentials($locked, $before, array_diff($before->workingSecrets($now), $locked->workingSecrets($now)) !== [], $actorId);

            $until = $locked->previous_secret_expires_at;
            $this->events->dispatch(new ProviderChanged(ProviderChanged::CLIENT_SECRET_ROTATED, $locked->id, $actorId, [
                'previous_secret_until' => $until === null ? null : UtcDateTime::of($until)->format(DATE_ATOM),
            ]));
        });

        return $secret;
    }

    /**
     * Retire the client, for good: it is revoked, so it signs nobody in, is
     * found nowhere and its ID is never registered again (a new client takes
     * its place), and everything that worked there stops, in one transaction
     * that locks it first: every code and token that works at it revoked
     * (Revocations::allAt()), its resources given up, with what agents were
     * allowed there (Resources::set()), so a new client may own them and
     * revives nothing, a logout token owed for each live IdP session it is
     * in (SecurityEvents::clientRetired()), and its stream removed with the
     * SETs still owed on it (Streams::remove()), and the admin roles over it
     * revoked, each with its row (AdminRoles::revokeAllOver()). Its
     * assignments, grants, the consents people gave it and audit rows stay. A
     * client known by its metadata document is never fetched again.
     *
     * @param  string|null  $actorId  who retired it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException when it was retired already
     */
    public function retire(Client $client, ?string $actorId = null): void
    {
        $this->db->transaction(function () use ($client, $actorId) {
            $locked = Client::query()->lockedForUpdate($client->id)->firstOrFail();

            if ($locked->revoked) {
                throw ValidationException::withMessages(['client' => "\"{$locked->name}\" is already retired (client)."]);
            }

            $locked->forceFill(['revoked' => true, 'revoked_at' => UtcDateTime::now($this->clock)])->save();
            $this->revocations->allAt($locked);
            $this->resources->set($locked, [], $actorId);
            $this->securityEvents->clientRetired($locked);
            $this->streams->remove($locked, $actorId);
            $this->adminRoles->revokeAllOver(RoleScope::client($locked->id), $actorId);
            $this->events->dispatch(new ProviderChanged(ProviderChanged::CLIENT_RETIRED, $locked->id, $actorId, ['name' => $locked->name]));
        });
    }

    /**
     * Forget the secrets clients replaced once they stop working.
     *
     * @return int how many
     */
    public function forgetExpiredPreviousSecrets(): int
    {
        return Client::query()->where('previous_secret_expires_at', '<=', UtcDateTime::now($this->clock))
            ->update(['previous_secret' => null, 'previous_secret_expires_at' => null]);
    }

    /**
     * The client's secret, hashed. The one it replaces keeps working for as
     * long as the registration asks ($keepPreviousFor), and no longer than
     * that; registering the same secret again changes nothing. A public
     * client has none, so any it had stop at once.
     *
     * @return array<string, mixed>
     */
    private function secrets(Client $client, #[SensitiveParameter] ?string $secret, ?CarbonInterval $keepPreviousFor): array
    {
        if ($secret === null) {
            return ['secret' => null, 'previous_secret' => null, 'previous_secret_expires_at' => null];
        }

        if ($client->secret !== null && $this->hasher->check($secret, $client->secret)) {
            return [];
        }

        $overlap = $client->secret === null ? null : $keepPreviousFor;

        return [
            'secret' => $this->hasher->make($secret),
            'previous_secret' => $overlap === null ? null : $client->secret,
            'previous_secret_expires_at' => $overlap === null ? null : UtcDateTime::of($this->clock->now()->add($overlap)),
        ];
    }
}
