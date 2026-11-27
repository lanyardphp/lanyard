<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Access\ClientAccess;
use Lanyard\Lanyard;
use Lanyard\Support\UtcDateTime;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * A relying party, registered by an admin (Lanyard\Clients\Clients).
 *
 * @property non-empty-string $id
 * @property string $name
 * @property string|null $secret hashed; null for a public client (lanyard:client --public)
 * @property string|null $previous_secret hashed: the secret this one replaced
 * @property CarbonInterface|null $previous_secret_expires_at until when the previous secret still works
 * @property list<string> $redirect_uris
 * @property list<string> $post_logout_redirect_uris
 * @property string|null $backchannel_logout_uri
 * @property list<string> $grant_types
 * @property list<string> $scopes
 * @property string|null $sector
 * @property bool $require_pkce
 * @property bool $revoked retired (Clients::retire()), or revoked by hand before there was a way to retire one
 * @property CarbonInterface|null $revoked_at when it was retired
 * @property ClientAccess $access everyone, or only those assigned to it (Lanyard\Access\Access answers who)
 * @property bool $requestable whether someone it doesn't admit may ask to use it (Lanyard\Access\AccessRequests)
 * @property string|null $min_acr the least level anyone signs in to it at, one the host declares (Clients::setMinimumAcr())
 * @property array<string, string>|null $claim_map claim name => the path on the host's user model it's read from, released with profile (Clients::mapClaims())
 * @property string|null $initiate_login_uri where the launcher sends someone to sign in to it (Clients::setInitiateLoginUri())
 * @property bool $claim_groups_named whether its groups claim names only the groups named for it, however many of them are left (Lanyard\Access\ClaimGroups)
 * @property bool $first_party whether people sign in to it without being asked to consent (Lanyard\Consent\Consents)
 * @property bool $metadata_document whether it was stored from the metadata document its ID is the URL of (Lanyard\Clients\MetadataDocuments)
 * @property CarbonInterface|null $metadata_document_fetched_at
 * @property CarbonInterface|null $metadata_document_expires_at until when its stored document is used without fetching it again
 */
class Client extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['secret', 'previous_secret'];

    /** The column's default, for a client made in this request. */
    protected $attributes = ['first_party' => true, 'metadata_document' => false];

    public function getTable(): string
    {
        return Lanyard::table('clients');
    }

    /**
     * Those still clients: a revoked one is found nowhere, signs nobody in,
     * can't be asked for and is told nothing, but for the logout tokens it
     * was owed when it was retired (SendLogoutToken).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notRevoked(Builder $query): void
    {
        $query->where('revoked', false);
    }

    /**
     * These clients locked for update, in ID order, revoked ones too. In ID
     * order, so transactions that lock several wait on each other in one
     * order and never deadlock. A change that signs people out (Removals)
     * takes this as the first statement of its transaction, before it reads
     * the assignment, the membership or the clients it changes: a plain read
     * before it would fix the snapshot MySQL's repeatable read reads who
     * lost access from, and a first sign in that committed in between would
     * be missed (no tokens revoked, no logout token owed). A subquery of IDs
     * is read inside the locking statement itself, so nothing is read first.
     * MySQL may run that subquery as a semi-join, which may not lock
     * in ID order (unconfirmed; PostgreSQL keeps it); look here if deadlocks show.
     *
     * @param  Builder<self>  $query
     * @param  string|array<string>|QueryBuilder  $ids  the IDs, or a subquery that selects them
     */
    #[Scope]
    protected function lockedForUpdate(Builder $query, string|array|QueryBuilder $ids): void
    {
        $query->whereIn('id', is_string($ids) ? [$ids] : $ids)->orderBy('id')->lockForUpdate();
    }

    /**
     * These clients, unless revoked, read with a shared lock in ID order (as
     * lockedForUpdate() locks them): a change holding one locked for update
     * makes this wait until it commits, and one that comes after waits for
     * this transaction.
     *
     * @param  Builder<self>  $query
     * @param  string|array<string>  $ids
     */
    #[Scope]
    protected function sharedLocked(Builder $query, string|array $ids): void
    {
        $query->notRevoked()->whereIn('id', is_string($ids) ? [$ids] : $ids)->orderBy('id')->sharedLock();
    }

    protected function casts(): array
    {
        return [
            'previous_secret_expires_at' => UtcDateTime::class,
            'redirect_uris' => 'array',
            'post_logout_redirect_uris' => 'array',
            'grant_types' => 'array',
            'scopes' => 'array',
            'require_pkce' => 'boolean',
            'revoked' => 'boolean',
            'revoked_at' => UtcDateTime::class,
            'access' => ClientAccess::class,
            'requestable' => 'boolean',
            'claim_map' => 'array',
            'claim_groups_named' => 'boolean',
            'first_party' => 'boolean',
            'metadata_document' => 'boolean',
            'metadata_document_fetched_at' => UtcDateTime::class,
            'metadata_document_expires_at' => UtcDateTime::class,
        ];
    }

    public function confidential(): bool
    {
        return $this->secret !== null;
    }

    /**
     * Its secret, or the one it replaced while that one still works: a
     * client's servers can't all switch to a new secret at the same moment.
     * Read on the clock the window was set on (Clients).
     */
    public function acceptsSecret(Hasher $hasher, ClockInterface $clock, #[SensitiveParameter] string $secret): bool
    {
        foreach ($this->workingSecrets($clock->now()) as $hashed) {
            if ($hasher->check($secret, $hashed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The hashes of the secrets it accepts at that moment: its secret, and
     * the one it replaced until its window closes. Comparing them before and
     * after a registration tells whether one stopped working (Clients).
     *
     * @return list<string>
     */
    public function workingSecrets(DateTimeInterface $at): array
    {
        return [
            ...($this->secret === null ? [] : [$this->secret]),
            // Compared as any DateTimeInterface: just after a registration
            // fills it, the cast hands back the time it was given.
            ...($this->previous_secret !== null && $this->previous_secret_expires_at !== null && $this->previous_secret_expires_at > $at ? [$this->previous_secret] : []),
        ];
    }

    /**
     * Which secrets it has now, as a digest of their hashes: what a request
     * authenticated with, to tell later whether they were replaced in
     * between (AccessTokenRepository). Not a secret itself.
     */
    public function secretsDigest(): string
    {
        return hash('sha256', ($this->secret ?? '')."\n".($this->previous_secret ?? ''));
    }

    /**
     * Only a confidential client can be let off PKCE: it proves who it is
     * when redeeming a code, while for a public client PKCE is the only
     * thing that stops someone else redeeming a stolen one.
     */
    public function requiresPkce(): bool
    {
        return $this->require_pkce || ! $this->confidential();
    }

    /** Where its subjects come from: the sector an admin put it in, or else a sector of its own. */
    public function subjectSector(): string
    {
        return $this->sector ?? $this->id;
    }

    public function handlesGrant(string $grantType): bool
    {
        return in_array($grantType, $this->grant_types, true);
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * The host of its client ID when that is the URL of its metadata
     * document (draft-ietf-oauth-client-id-metadata-document): what tells
     * people whose app it is. Null for a client an operator registered,
     * whose ID is a UUID.
     */
    public function metadataDocumentHost(): ?string
    {
        return str_starts_with($this->id, 'https://') ? (parse_url($this->id, PHP_URL_HOST) ?: null) : null;
    }
}
