# The public API in 0.x

<!-- Written by bin/ci/public-api from the packages; bin/ci/lint fails when it is not current. -->

`lanyard/keyring` requires `keyring/keyring` `^0.8.2`. A new minor version of Keyring comes with a new minor version of all five Lanyard packages.

This is what the five packages offer in 0.x, and what may still change before 1.0.0: a patch version keeps all of it, while a minor version may remove a part of it, or change it in a way that breaks code using it, as [RELEASING.md](../RELEASING.md#deprecations) says, always in `UPGRADING.md` and marked `@deprecated` a minor version before where it can be. What it doesn't list may change in any release: classes and members marked `@internal`, private members, protected ones other than abstract methods and a trait's (which the class using it implements or calls), the members a class inherits from Laravel, and the views' markup and messages.

Defaults and paths are those of each package's config file, with the issuer `https://idp.example`; tables are as SQLite has them after the package's migrations. A setting given beside a route is the one that adds it. Any change to what is listed fails `bin/ci/lint` until this file is written again, so it shows in review.

## lanyard/lanyard

### Classes

```php
namespace Lanyard\Access;

final readonly class Access
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock);
    public function anyoneMayUse(\Lanyard\Models\Client $client): bool;
    public function clientsUsableBy(string $userId): \Illuminate\Database\Eloquent\Builder;
    public function forget(string $userId): void;
    public function groupMinimums(string $userId): array;
    public function isOpenToEveryone(\Lanyard\Models\Client $client): bool;
    public function mayUse(string $userId, \Lanyard\Models\Client $client): bool;
    public function peopleWhoMayUse(\Lanyard\Models\Client $client, ?\Illuminate\Database\Query\Builder $among = null): \Illuminate\Database\Query\Builder;
}

final readonly class AccessRequests
{
    public const int REASON_MAX_LENGTH = 500;
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Access\Access $access, \Lanyard\Access\Assignments $assignments, \Lanyard\Access\Expiries $expiries, \Lanyard\Contracts\People $people, \Psr\Clock\ClockInterface $clock, \Illuminate\Contracts\Events\Dispatcher $events);
    public function approve(int $id, ?string $approverId, \DateTimeInterface|string|null $expires): \Lanyard\Access\Models\AccessRequest;
    public function closePending(string $userId, ?string $actorId): int;
    public function deny(int $id, ?string $approverId, ?string $reason): \Lanyard\Access\Models\AccessRequest;
    public function hasPending(string $userId, \Lanyard\Models\Client $client): bool;
    public function listPending(): \Illuminate\Database\Eloquent\Collection;
    public function request(string $userId, string $clientId, ?string $reason): \Lanyard\Access\Models\AccessRequest;
    public function setRequestable(\Lanyard\Models\Client $client, bool $requestable, ?string $actorId): void;
}

final readonly class AccessReview
{
    public readonly ?string $clientId;
    public readonly \DateTimeImmutable $deadline;
    public readonly bool $ended;
    public readonly ?int $groupId;
    public readonly int $id;
    public readonly \DateTimeImmutable $startedAt;
    public readonly ?string $startedBy;
    public function __construct(int $id, ?int $groupId, ?string $clientId, ?string $startedBy, \DateTimeImmutable $startedAt, \DateTimeImmutable $deadline, bool $ended);
}

final readonly class AccessReviewItem
{
    public readonly ?\DateTimeImmutable $decidedAt;
    public readonly ?string $decidedBy;
    public readonly ?\Lanyard\Access\ReviewDecision $decision;
    public readonly int $id;
    public readonly ?\DateTimeImmutable $lastSignInAt;
    public readonly ?string $lastSignInClientId;
    public readonly int $reviewId;
    public readonly string $userId;
    public function __construct(int $id, int $reviewId, string $userId, ?\DateTimeImmutable $lastSignInAt, ?string $lastSignInClientId, ?\Lanyard\Access\ReviewDecision $decision, ?string $decidedBy, ?\DateTimeImmutable $decidedAt);
}

final readonly class AccessReviews
{
    public const int DEFAULT_DAYS = 14;
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock, \Illuminate\Contracts\Events\Dispatcher $events, \Lanyard\Access\Groups $groups, \Lanyard\Access\Members $members, \Lanyard\Access\Assignments $assignments);
    public function all(): array;
    public function decide(int $itemId, \Lanyard\Access\ReviewDecision $decision, ?string $reason, ?string $actorId): \Lanyard\Access\AccessReviewItem;
    public function find(int $id): ?\Lanyard\Access\AccessReview;
    public function item(int $id): ?\Lanyard\Access\AccessReviewItem;
    public function items(\Lanyard\Access\AccessReview $review): array;
    public function start(\Lanyard\Access\Models\Group|\Lanyard\Models\Client $of, ?string $actorId, ?\DateTimeInterface $deadline = null): \Lanyard\Access\AccessReview;
}

final readonly class Assignments
{
    public function assignApproved(\Lanyard\Models\Client $client, string $userId, ?\Carbon\CarbonImmutable $expiresAt, string $approverId): void;
    public function assignGroup(\Lanyard\Models\Client $client, string $group, \DateTimeInterface|string|null $expires, ?string $actorId): void;
    public function assignPerson(\Lanyard\Models\Client $client, string $login, \DateTimeInterface|string|null $expires, ?string $actorId): void;
    public function of(\Lanyard\Models\Client $client): \Illuminate\Database\Eloquent\Collection;
    public function replaceGroups(\Lanyard\Models\Client $client, array $groups, ?string $actorId): array;
    public function setAccess(\Lanyard\Models\Client $client, \Lanyard\Access\ClientAccess $access, ?string $actorId): array;
    public function setPersonExpiry(\Lanyard\Models\Client $client, string $login, \DateTimeInterface|string|null $expires, ?string $actorId): bool;
    public function unassignGroup(\Lanyard\Models\Client $client, string $group, ?string $actorId): bool;
    public function unassignPerson(\Lanyard\Models\Client $client, string $login, ?string $actorId): bool;
    public function unassignPersonById(\Lanyard\Models\Client $client, string $userId, ?string $actorId, array $details = []): bool;
    public function unassignPersonEverywhere(string $userId, ?string $actorId): int;
}

final readonly class ClaimGroups
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Access\Groups $groups, \Illuminate\Contracts\Events\Dispatcher $events, \Psr\Clock\ClockInterface $clock);
    public function claimFor(string $userId, \Lanyard\Models\Client $client): array;
    public function of(\Lanyard\Models\Client $client): \Illuminate\Database\Eloquent\Collection;
    public function set(\Lanyard\Models\Client $client, array $groups, ?string $actorId): void;
}

enum ClientAccess: string
{
    case Everyone = 'everyone';
    case Assigned = 'assigned';
}

final readonly class Expiries
{
    public function __construct(\Psr\Clock\ClockInterface $clock);
    public function parse(\DateTimeInterface|string|null $given, string $argument = 'expires'): ?\Carbon\CarbonImmutable;
}

final readonly class Groups
{
    public function all(): \Illuminate\Database\Eloquent\Collection;
    public function allNamed(array $names, string $argument = 'groups'): \Illuminate\Database\Eloquent\Collection;
    public function applySettings(string $name, array $settings, bool $applyNow = false, ?string $actorId = null, bool $create = false): array;
    public function clientsOf(\Lanyard\Access\Models\Group $group): \Illuminate\Database\Eloquent\Collection;
    public function create(string $name, ?string $displayName, ?string $actorId): \Lanyard\Access\Models\Group;
    public function delete(string $name, ?string $actorId): void;
    public function named(string $name, string $argument = 'group'): \Lanyard\Access\Models\Group;
    public function rename(string $name, string $displayName, ?string $actorId): \Lanyard\Access\Models\Group;
    public function setMinimumAcr(string $name, ?string $acr, ?string $actorId): \Lanyard\Access\Models\Group;
    public function withClientsLocked(\Lanyard\Access\Models\Group $group, \Closure $change): mixed;
}

final readonly class Launcher
{
    public function appsFor(string $userId): array;
    public function requestableBy(string $userId): array;
}

final readonly class LauncherApp
{
    public readonly string $clientId;
    public readonly string $name;
    public readonly string $url;
    public function __construct(string $clientId, string $name, string $url);
}

final readonly class Live
{
    public function __construct(\DateTimeInterface $now);
    public function __invoke(\Illuminate\Contracts\Database\Query\Builder $query): void;
}

final readonly class Members
{
    public function add(string $group, string $login, \DateTimeInterface|string|null $expires, ?string $actorId): void;
    public function of(string $group): \Illuminate\Database\Eloquent\Collection;
    public function remove(string $group, string $login, ?string $actorId): bool;
    public function removeById(\Lanyard\Access\Models\Group $group, string $userId, ?string $actorId, array $details = []): bool;
    public function removeEverywhere(string $userId, ?string $actorId): int;
    public function setExpiry(string $group, string $login, \DateTimeInterface|string|null $expires, ?string $actorId): bool;
}

final readonly class RaisedMinimums
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Lanyard\SecurityEvents\SecurityEvents $events, \Psr\Clock\ClockInterface $clock, \Lanyard\OAuth\Revocations $revocations);
    public function applyAt(\Lanyard\Models\Client $client): array;
    public function applyEverywhere(): array;
    public function applyToMembersOf(\Lanyard\Access\Models\Group $group): array;
}

enum RequestState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Denied = 'denied';
}

final readonly class RequestableApp
{
    public readonly string $clientId;
    public readonly string $name;
    public readonly ?\Lanyard\Access\RequestState $requestState;
    public function __construct(string $clientId, string $name, ?\Lanyard\Access\RequestState $requestState);
}

enum ReviewDecision: string
{
    case Keep = 'keep';
    case Remove = 'remove';
}
```

```php
namespace Lanyard\Access\Events;

final readonly class AccessChanged implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public const string ASSIGNED = 'assigned';
    public const string ASSIGNMENT_EXPIRY_SET = 'assignment_expiry_set';
    public const string CLAIM_GROUP_ADDED = 'claim_group_added';
    public const string CLAIM_GROUP_REMOVED = 'claim_group_removed';
    public const string CLIENT_ACCESS_SET = 'client_access_set';
    public const string CLIENT_CLAIM_MAPPED = 'client_claim_mapped';
    public const string CLIENT_MINIMUM_SET = 'client_minimum_set';
    public const string CLIENT_REQUESTABLE_SET = 'client_requestable_set';
    public const string GROUP_CREATED = 'group_created';
    public const string GROUP_DELETED = 'group_deleted';
    public const string GROUP_MINIMUM_SET = 'group_minimum_set';
    public const string GROUP_RENAMED = 'group_renamed';
    public const string MEMBER_ADDED = 'member_added';
    public const string MEMBER_EXPIRY_SET = 'member_expiry_set';
    public const string MEMBER_REMOVED = 'member_removed';
    public const string MINIMUM_APPLIED = 'minimum_applied';
    public const string REQUESTED = 'requested';
    public const string REQUEST_APPROVED = 'request_approved';
    public const string REQUEST_DENIED = 'request_denied';
    public const string UNASSIGNED = 'unassigned';
    public readonly ?string $actorId;
    public readonly string $change;
    public readonly array $details;
    public readonly ?string $userId;
    public function __construct(string $change, ?string $userId, ?string $actorId, array $details);
}

final readonly class AccessReviewChanged
{
    public const string DECIDED = 'review_decided';
    public const string STARTED = 'review_started';
    public readonly ?string $actorId;
    public readonly string $change;
    public readonly ?string $clientId;
    public readonly array $details;
    public readonly ?int $groupId;
    public readonly ?string $reason;
    public readonly int $reviewId;
    public readonly ?string $userId;
    public function __construct(string $change, int $reviewId, ?string $userId, ?string $actorId, ?string $clientId, ?int $groupId, ?string $reason = null, array $details = []);
}
```

```php
namespace Lanyard\Access\Models;

class AccessRequest extends \Illuminate\Database\Eloquent\Model
{
    public function client(): \Illuminate\Database\Eloquent\Relations\BelongsTo;
    public function getTable(): string;
}

class ClientAssignment extends \Illuminate\Database\Eloquent\Model
{
    public const UPDATED_AT = null;
    public function client(): \Illuminate\Database\Eloquent\Relations\BelongsTo;
    public function getTable(): string;
    public function group(): \Illuminate\Database\Eloquent\Relations\BelongsTo;
}

class ClientClaimGroup extends \Illuminate\Database\Eloquent\Model
{
    public $timestamps;
    public function getTable(): string;
}

class Group extends \Illuminate\Database\Eloquent\Model
{
    public function getTable(): string;
}

class GroupMember extends \Illuminate\Database\Eloquent\Model
{
    public const UPDATED_AT = null;
    public function getTable(): string;
    public function group(): \Illuminate\Database\Eloquent\Relations\BelongsTo;
}
```

```php
namespace Lanyard\Admin;

enum Ability
{
    case ReadConsole;
    case GrantRoles;
    case ManageSigningKeys;
    case ExportAuditLog;
    case ChangeAppSettings;
    case RetryDeliveries;
    case RegisterApps;
    case RetireApps;
    case MakeAppFirstParty;
    case ManageMembers;
    case ChangeGroupMinimum;
    case EndSessions;
    case ManageAppAccess;
    case DecideAccessRequests;
    case RunAccessReviews;
    case ManageGroups;
    case ResetFactors;
    case UnlockAccounts;
    case InvitePeople;
    case OffboardPeople;
    public function heldBy(\Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, ?\Lanyard\Admin\RoleScope $over = null): bool;
}

final readonly class AdminRole
{
    public readonly ?\DateTimeImmutable $activatedAt;
    public readonly ?string $activeReason;
    public readonly ?\DateTimeImmutable $activeUntil;
    public readonly bool $breakGlass;
    public readonly ?string $grantedBy;
    public readonly int $id;
    public readonly \Lanyard\Admin\Role $role;
    public readonly \Lanyard\Admin\RoleScope $scope;
    public readonly bool $standing;
    public readonly string $userId;
    public function __construct(int $id, string $userId, \Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, ?string $grantedBy, ?\DateTimeImmutable $activatedAt, ?\DateTimeImmutable $activeUntil, ?string $activeReason, bool $breakGlass, bool $standing = false);
    public function isActive(): bool;
}

final readonly class AdminRoles
{
    public const int BREAK_GLASS_MINUTES = 60;
    public const int REASON_MAX_LENGTH = 500;
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock, \Illuminate\Contracts\Config\Repository $config, \Illuminate\Contracts\Events\Dispatcher $events, \Lanyard\Contracts\People $people, \Lanyard\Contracts\SignInGate $signIns, \Psr\Log\LoggerInterface $log);
    public function activate(string $userId, \Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, int $minutes, string $reason): \Lanyard\Admin\AdminRole;
    public function active(string $userId): array;
    public function all(): array;
    public function allows(string $userId, \Lanyard\Admin\Ability $ability, ?\Lanyard\Admin\RoleScope $over = null, ?string $onPerson = null): bool;
    public function breakGlass(string $userId, string $reason): \Lanyard\Admin\AdminRole;
    public function end(string $userId, \Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, ?string $actorId): bool;
    public function endExpired(): int;
    public function grant(string $userId, \Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, ?string $actorId): bool;
    public function of(string $userId): array;
    public static function reason(string $reason): string;
    public function revoke(string $userId, \Lanyard\Admin\Role $role, \Lanyard\Admin\RoleScope $scope, ?string $actorId): bool;
    public function revokeAll(string $userId, ?string $actorId): int;
    public function revokeAllOver(\Lanyard\Admin\RoleScope $scope, ?string $actorId): void;
}

enum Role: string
{
    case Owner = 'owner';
    case AppAdmin = 'app-admin';
    case AccessAdmin = 'access-admin';
}

final readonly class RoleScope
{
    public const string CLIENT = 'client';
    public const string EVERYTHING = 'everything';
    public const string GROUP = 'group';
    public readonly string $id;
    public readonly string $type;
    public static function client(string $id): \Lanyard\Admin\RoleScope;
    public function clientId(): ?string;
    public function equals(\Lanyard\Admin\RoleScope $other): bool;
    public static function everything(): \Lanyard\Admin\RoleScope;
    public static function group(int $id): \Lanyard\Admin\RoleScope;
    public function groupId(): ?int;
    public function isEverything(): bool;
}
```

```php
namespace Lanyard\Agents;

final readonly class YourAgent
{
    public readonly array $apps;
    public readonly string $clientId;
    public readonly ?\DateTimeImmutable $consentedAt;
    public readonly ?string $host;
    public readonly ?\DateTimeImmutable $lastUsedAt;
    public readonly string $name;
    public readonly array $scopes;
    public function __construct(string $clientId, string $name, ?string $host, array $apps, array $scopes, ?\DateTimeImmutable $consentedAt, ?\DateTimeImmutable $lastUsedAt);
}

final readonly class YourAgents
{
    public function of(string $userId): array;
    public function withdraw(string $userId, string $clientId): void;
}
```

```php
namespace Lanyard\Assurance;

final readonly class AcrLevels
{
    public function all(): array;
    public function known(array $values): array;
    public function meets(string $level, string $required): bool;
    public static function of(\Lanyard\Contracts\Assurance $assurance): \Lanyard\Assurance\AcrLevels;
    public function strongestMetBy(string $level, array $values): ?string;
    public function weakest(): string;
    public function weakestOf(array $asked): ?string;
}

final readonly class AssuranceRequirement
{
    public readonly string $acr;
    public readonly ?int $verifiedSince;
    public function __construct(string $acr, ?int $verifiedSince);
    public function atLeast(string $acr, \Lanyard\Assurance\AcrLevels $levels): \Lanyard\Assurance\AssuranceRequirement;
}

final readonly class AuthenticationContext
{
    public readonly string $acr;
    public readonly array $amr;
    public readonly int $authTime;
    public function __construct(string $acr, array $amr, int $authTime);
}

final readonly class Minimums
{
    public const string MINIMUM_ACR = 'lanyard.minimum_acr';
    public function __construct(\Lanyard\Access\Access $access, \Illuminate\Contracts\Config\Repository $config, \Lanyard\Contracts\Assurance $assurance);
    public function allMetBy(string $level, \Lanyard\Models\Client $client, string $userId, ?\Lanyard\Models\Client $resourceOwner = null): bool;
    public function of(\Lanyard\Models\Client $client, string $userId, ?\Lanyard\Models\Client $resourceOwner = null): array;
}
```

```php
namespace Lanyard\Audit;

final readonly class AuditEvent
{
    public readonly string $action;
    public readonly ?string $actorId;
    public readonly ?string $clientId;
    public readonly array $details;
    public readonly ?int $groupId;
    public readonly int $id;
    public readonly \DateTimeImmutable $occurredAt;
    public readonly ?string $reason;
    public readonly ?string $userId;
    public function __construct(int $id, \DateTimeImmutable $occurredAt, ?string $actorId, string $action, ?string $userId, ?string $clientId, ?int $groupId, array $details, ?string $reason);
    public static function time(\DateTimeInterface $at): string;
    public function toArray(): array;
}

final readonly class AuditFilter
{
    public readonly array $actions;
    public readonly ?string $actorId;
    public readonly ?string $clientId;
    public readonly ?array $clientIds;
    public readonly ?int $groupId;
    public readonly ?\DateTimeInterface $since;
    public readonly ?\DateTimeInterface $until;
    public readonly ?string $userId;
    public function __construct(array $actions = [], ?string $actorId = null, ?string $userId = null, ?string $clientId = null, ?int $groupId = null, ?\DateTimeInterface $since = null, ?\DateTimeInterface $until = null, ?array $clientIds = null);
    public function toArray(): array;
}

final readonly class AuditLog
{
    public const string CONSENT_GIVEN = 'consent_given';
    public const string CONSENT_WITHDRAWN = 'consent_withdrawn';
    public const string EXPORTED = 'audit_exported';
    public const string LOGOUT_DELIVERED = 'logout_delivered';
    public const string LOGOUT_FAILED = 'logout_failed';
    public const string REFRESH_TOKEN_REUSED = 'refresh_token_reused';
    public const string SIGNAL_RECEIVED = 'signal_received';
    public const string SIGNED_IN = 'signed_in';
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock, \Illuminate\Contracts\Config\Repository $config);
    public function export(\Lanyard\Audit\AuditFilter $filter, \Lanyard\Audit\ExportFormat $format, ?string $actorId): \Generator;
    public function page(\Lanyard\Audit\AuditFilter $filter, ?int $before = null, int $limit = 50): array;
    public function prune(): int;
    public function record(string $action, ?string $actorId, ?string $userId = null, ?string $clientId = null, ?int $groupId = null, array $details = [], ?string $reason = null): void;
}

enum ExportFormat: string
{
    case Csv = 'csv';
    case JsonLines = 'jsonl';
}
```

```php
namespace Lanyard\Authorization;

final readonly class AuthenticationRequest
{
    public readonly ?string $acr;
    public readonly \Lanyard\Claims\ClaimsRequest $claims;
    public readonly ?int $maxAge;
    public readonly ?string $nonce;
    public readonly array $prompt;
    public function acrFor(string $level): string;
    public function asksForConsent(): bool;
    public function asksToSignInAgain(): bool;
    public function isFor(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Models\Client $client, \Lanyard\Subjects\Subjects $subjects): bool;
    public function isSilent(): bool;
    public function loginHintNames(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Contracts\People $people, array $scopes): bool;
}

final readonly class AuthenticationRequests
{
    public function clientFor(\Illuminate\Http\Request $request): ?\Lanyard\Models\Client;
    public function loginHintFor(\Illuminate\Http\Request $request): string;
    public function read(\Illuminate\Http\Request $request, \League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface $authRequest, \Lanyard\Models\Client $client, \Lanyard\Assurance\AcrLevels $levels, bool $forResource = false): \Lanyard\Authorization\AuthenticationRequest;
}
```

```php
namespace Lanyard\Claims;

class AttributeClaims implements \Lanyard\Contracts\ClaimsResolver
{
    public function claims(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Models\Client $client, array $scopes): array;
}

final readonly class ClaimsRequest
{
    public const string ID_TOKEN = 'id_token';
    public const string USERINFO = 'userinfo';
    public function acceptsSubject(\Closure $subject): bool;
    public function essentialAcrValues(): array;
    public function forClient(\Lanyard\Models\Client $client, array $requested): \Lanyard\Claims\ClaimsRequest;
    public static function fromArray(array $claims): \Lanyard\Claims\ClaimsRequest;
    public function in(string $location): array;
    public static function matches(mixed $value, array $request): bool;
    public static function parse(mixed $parameter): \Lanyard\Claims\ClaimsRequest;
    public function toArray(): array;
}

final readonly class MappedClaims
{
    public function __construct(\Illuminate\Auth\AuthManager $auth, \Illuminate\Contracts\Config\Repository $config);
    public function check(array $map): void;
    public static function mayMap(string $name): bool;
    public function of(\Illuminate\Contracts\Auth\Authenticatable $user, array $map): array;
}
```

```php
namespace Lanyard\Clients;

enum ClientKind: string
{
    case Confidential = 'confidential';
    case Public = 'public';
    case MetadataDocument = 'metadata-document';
    case Retired = 'retired';
    public function narrow(\Illuminate\Database\Eloquent\Builder $clients): void;
    public static function of(\Lanyard\Models\Client $client): \Lanyard\Clients\ClientKind;
}

final readonly class ClientRegistration
{
    public const array DEFAULT_SCOPES = ['openid', 'email', 'profile'];
    public readonly ?\Lanyard\Access\ClientAccess $access;
    public readonly ?string $backchannelLogoutUri;
    public readonly ?array $claimMap;
    public readonly bool $clientCredentials;
    public readonly string $id;
    public readonly ?string $initiateLoginUri;
    public readonly ?\Carbon\CarbonInterval $keepPreviousSecretFor;
    public readonly ?string $minAcr;
    public readonly string $name;
    public readonly bool $pkceOptional;
    public readonly array $postLogoutRedirectUris;
    public readonly bool $public;
    public readonly array $redirectUris;
    public readonly ?bool $requestable;
    public readonly ?array $resources;
    public readonly array $scopes;
    public readonly ?string $secret;
    public readonly ?string $sector;
    public function __construct(string $name, array $redirectUris, array $postLogoutRedirectUris, ?string $backchannelLogoutUri, array $scopes, bool $clientCredentials, ?string $sector, bool $pkceOptional, string $id, ?string $secret, ?\Carbon\CarbonInterval $keepPreviousSecretFor, ?\Lanyard\Access\ClientAccess $access, ?bool $requestable, ?string $minAcr, ?array $claimMap, ?string $initiateLoginUri, bool $public = false, ?array $resources = null);
    public function grantTypes(): array;
}

final readonly class ClientRegistrations
{
    public function check(\Lanyard\Clients\ClientRegistration $registration): \Lanyard\Clients\ClientRegistration;
    public function checkEndpointUrl(string $url): void;
    public function checkInitiateLoginUri(string $uri, array $redirectUris): void;
    public function checkMinimumAcr(string $acr): void;
    public function checkPreviousSecretWindow(?\Carbon\CarbonInterval $keepFor): void;
    public function checkResources(array $resources): void;
    public static function isOnTheOriginOfOneOf(string $url, array $redirectUris): bool;
    public function make(string $name, array $redirectUris, array $postLogoutRedirectUris = [], ?string $backchannelLogoutUri = null, ?array $scopes = null, bool $clientCredentials = false, ?string $sector = null, bool $pkceOptional = false, ?string $id = null, ?string $secret = null, ?\Carbon\CarbonInterval $keepPreviousSecretFor = null, ?\Lanyard\Access\ClientAccess $access = null, ?bool $requestable = null, ?string $minAcr = null, ?array $claimMap = null, ?string $initiateLoginUri = null, bool $public = false, ?array $resources = null): \Lanyard\Clients\ClientRegistration;
    public static function redirectUriRules(bool $httpsRequired): array;
}

class Clients
{
    public function all(?\Lanyard\Clients\ClientKind $kind = null): \Illuminate\Database\Eloquent\Collection;
    public function applySettings(\Lanyard\Models\Client $client, array $settings, bool $applyNow = false, ?string $actorId = null): array;
    public function authenticates(\Lanyard\Models\Client $client, string $secret): bool;
    public function fetchesOnFind(string $id): bool;
    public function find(string $id): ?\Lanyard\Models\Client;
    public function findFor(\Illuminate\Http\Request $request, string $id): ?\Lanyard\Models\Client;
    public function forgetExpiredPreviousSecrets(): int;
    public function mapClaims(\Lanyard\Models\Client $client, array $paths, ?string $actorId): void;
    public function register(\Lanyard\Clients\ClientRegistration $registration, ?string $actorId = null): \Lanyard\Models\Client;
    public function registerWithOutcome(\Lanyard\Clients\ClientRegistration $registration, ?string $actorId = null): \Lanyard\Clients\RegistrationOutcome;
    public function retire(\Lanyard\Models\Client $client, ?string $actorId = null): void;
    public function rotateSecret(\Lanyard\Models\Client $client, ?\Carbon\CarbonInterval $keepPreviousFor = null, ?string $actorId = null): string;
    public function setFirstParty(\Lanyard\Models\Client $client, bool $firstParty, ?string $actorId = null): void;
    public function setInitiateLoginUri(\Lanyard\Models\Client $client, ?string $uri, ?string $actorId = null): void;
    public function setMinimumAcr(\Lanyard\Models\Client $client, ?string $acr, ?string $actorId): void;
    public function setRefreshTokens(\Lanyard\Models\Client $client, bool $enabled, ?string $actorId = null): void;
    public function stored(string $id): ?\Lanyard\Models\Client;
}

final readonly class RegistrationOutcome
{
    public readonly \Lanyard\Models\Client $client;
    public readonly bool $streamRemoved;
    public function __construct(\Lanyard\Models\Client $client, bool $streamRemoved);
}
```

```php
namespace Lanyard\Consent;

final readonly class Consents
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock, \Illuminate\Contracts\Events\Dispatcher $events);
    public static function decoded(mixed $scopes): array;
    public function forgetResources(array $resources): void;
    public static function isLoopback(string $uri): bool;
    public static function isThirdParty(\Lanyard\Models\Client $client): bool;
    public static function mustInteract(\Lanyard\Models\Client $client, string $redirectUri): bool;
    public function peopleAllowing(): array;
    public function remember(string $userId, \Lanyard\Models\Client $client, ?string $resource, array $scopes): void;
    public function remembered(string $userId, \Lanyard\Models\Client $client, ?string $resource): array;
    public function withdraw(string $userId, string $clientId, ?string $actorId = null): void;
    public function withdrawAll(string $userId, ?string $actorId): int;
}
```

```php
namespace Lanyard\Contracts;

interface Assurance
{
    public function context(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): \Lanyard\Assurance\AuthenticationContext;
    public function levels(): array;
    public function meets(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): bool;
    public function stepUp(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): ?\Symfony\Component\HttpFoundation\Response;
}

interface ClaimsResolver
{
    public function claims(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Models\Client $client, array $scopes): array;
}

interface HostSessions
{
    public function current(\Illuminate\Http\Request $request): ?\Lanyard\Sessions\HostSession;
    public function isLive(string $handle, int $now): bool;
    public function signOut(\Illuminate\Http\Request $request): void;
    public function signOutEverywhere(string $userId): void;
}

interface People
{
    public function find(string $id): ?\Illuminate\Contracts\Auth\Authenticatable;
    public function findByLogin(string $login): ?\Illuminate\Contracts\Auth\Authenticatable;
    public function findMany(array $ids): array;
}

interface SignInGate
{
    public function allowsSignIn(\Illuminate\Contracts\Auth\Authenticatable $person): bool;
}
```

```php
namespace Lanyard\Events;

final readonly class AdminRoleChanged
{
    public const string ACTIVATED = 'admin_role_activated';
    public const string BREAK_GLASS_ACTIVATED = 'break_glass_activated';
    public const string ENDED = 'admin_role_ended';
    public const string GRANTED = 'admin_role_granted';
    public const string REVOKED = 'admin_role_revoked';
    public readonly ?string $actorId;
    public readonly string $change;
    public readonly ?string $clientId;
    public readonly array $details;
    public readonly ?int $groupId;
    public readonly ?string $reason;
    public readonly string $role;
    public readonly string $userId;
    public function __construct(string $change, string $userId, string $role, ?string $clientId, ?int $groupId, ?string $actorId, ?string $reason = null, array $details = []);
}

final readonly class ConsentGiven implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public readonly string $clientId;
    public readonly ?string $resource;
    public readonly array $scopes;
    public readonly string $userId;
    public function __construct(string $userId, string $clientId, ?string $resource, array $scopes);
}

final readonly class ConsentWithdrawn implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public readonly ?string $actorId;
    public readonly string $clientId;
    public readonly string $userId;
    public function __construct(string $userId, string $clientId, ?string $actorId);
}

final readonly class LogoutDelivered
{
    public readonly string $clientId;
    public readonly string $idpSessionId;
    public readonly ?string $securityEventId;
    public readonly ?string $userId;
    public function __construct(string $clientId, string $idpSessionId, ?string $securityEventId, ?string $userId = null);
}

final readonly class LogoutFailed
{
    public readonly string $clientId;
    public readonly string $error;
    public readonly string $idpSessionId;
    public readonly ?string $securityEventId;
    public readonly ?string $userId;
    public function __construct(string $clientId, string $idpSessionId, ?string $securityEventId, string $error, ?string $userId = null);
}

final readonly class PersonChanged implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public const string ENABLED = 'person_enabled';
    public const string FACTORS_RESET = 'factors_reset';
    public const string INVITED = 'person_invited';
    public const string OFFBOARDED = 'person_offboarded';
    public const string SESSIONS_ENDED = 'sessions_ended';
    public const string UNLOCKED = 'account_unlocked';
    public readonly ?string $actorId;
    public readonly string $change;
    public readonly array $details;
    public readonly ?string $reason;
    public readonly ?string $userId;
    public function __construct(string $change, ?string $userId, ?string $actorId, array $details = [], ?string $reason = null);
}

final readonly class ProviderChanged implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public const string CLIENT_REGISTERED = 'client_registered';
    public const string CLIENT_RETIRED = 'client_retired';
    public const string CLIENT_SECRET_ROTATED = 'client_secret_rotated';
    public const string CLIENT_SETTINGS_CHANGED = 'client_settings_changed';
    public const string SIGNAL_SENDER_REMOVED = 'signal_sender_removed';
    public const string SIGNAL_SENDER_SAVED = 'signal_sender_saved';
    public const string SIGNING_KEY_REVOKED = 'signing_key_revoked';
    public const string SIGNING_KEY_ROTATED = 'signing_key_rotated';
    public const string STREAM_REMOVED = 'stream_removed';
    public const string STREAM_SET = 'stream_set';
    public readonly ?string $actorId;
    public readonly string $change;
    public readonly ?string $clientId;
    public readonly array $details;
    public function __construct(string $change, ?string $clientId, ?string $actorId, array $details);
}

final readonly class RefreshTokenReused
{
    public readonly string $chainId;
    public readonly string $clientId;
    public readonly ?string $idpSessionId;
    public readonly string $userId;
    public function __construct(string $clientId, string $userId, string $chainId, ?string $idpSessionId);
}

final readonly class SignalReceived
{
    public readonly ?string $clientId;
    public readonly string $eventType;
    public readonly string $issuer;
    public readonly string $jti;
    public readonly ?string $userId;
    public function __construct(string $issuer, ?string $clientId, string $eventType, string $jti, ?string $userId);
}

final readonly class TokenIssued implements \Illuminate\Contracts\Events\ShouldDispatchAfterCommit
{
    public readonly ?string $acr;
    public readonly array $amr;
    public readonly string $clientId;
    public readonly string $grantType;
    public readonly ?string $idpSessionId;
    public readonly ?string $userId;
    public function __construct(string $clientId, ?string $userId, string $grantType, ?string $idpSessionId, ?string $acr = null, array $amr = []);
}
```

```php
namespace Lanyard\Exceptions;

final class CannotStepUp extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null);
}

final class MayNoLongerManageStream extends \RuntimeException
{
    public function __construct();
}

final class MissingAdapter extends \LogicException
{
    public static function for(string $contract, string $configKey, string $what): \Lanyard\Exceptions\MissingAdapter;
}

final class UnsafeInteractionsFrontend extends \LogicException
{
    public static function for(mixed $frontend): \Lanyard\Exceptions\UnsafeInteractionsFrontend;
}
```

```php
namespace Lanyard\Health;

final class Readiness
{
    public function heartbeat(): void;
    public function response(): \Illuminate\Http\JsonResponse;
}
```

```php
namespace Lanyard\Http\Controllers;

final readonly class AccessRequestController
{
    public const array AUTHORIZE_PARAMETERS = ['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'response_mode', 'nonce', 'display', 'prompt', 'max_age', 'ui_locales', 'claims_locales', 'id_token_hint', 'login_hint', 'acr_values', 'claims', 'code_challenge', 'code_challenge_method', 'resource'];
    public function __construct(\Illuminate\Contracts\Auth\Factory $auth, \Illuminate\Contracts\Config\Repository $config, \Illuminate\Cache\RateLimiter $limiter, \Illuminate\Routing\Redirector $redirector);
    public function __invoke(\Illuminate\Http\Request $request, \Lanyard\Access\AccessRequests $accessRequests): \Illuminate\Http\RedirectResponse;
    public function ask(\Illuminate\Http\Request $request, \Lanyard\Access\AccessRequests $accessRequests, string $userId, string $clientId): void;
    public static function authorizeParameters(\Illuminate\Http\Request $request): array;
}
```

```php
namespace Lanyard\Http;

final readonly class Interactions
{
    public const array ANSWERED = ['consent', 'no-access', 'logout'];
    public const string CONSENT = 'consent';
    public const string ERROR = 'error';
    public const string LOGOUT = 'logout';
    public const string NO_ACCESS = 'no-access';
    public function __construct(\Illuminate\Contracts\Auth\Factory $auth, \Illuminate\Contracts\Config\Repository $config, \Psr\Clock\ClockInterface $clock, \Illuminate\Routing\Redirector $redirector);
    public static function clientAsShown(\Lanyard\Models\Client $client): array;
    public function find(\Illuminate\Http\Request $request, string $kind, string $handle): array;
    public function forget(\Illuminate\Http\Request $request, string $handle): void;
    public static function frontendPath(mixed $configured): ?string;
    public function hand(\Illuminate\Http\Request $request, string $kind, array $page, array $context = [], int $status = 200): \Illuminate\Http\RedirectResponse;
    public function haveAFrontend(): bool;
}
```

```php
namespace Lanyard\Http\Middleware;

class DenyFraming
{
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}

class NoSniff
{
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}

class RefuseCookielessCrossSiteRequests
{
    public function __construct(\Illuminate\Contracts\Config\Repository $config);
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}
```

```php
namespace Lanyard;

final class Lanyard
{
    public static function table(string $name): string;
    public static function useTablePrefix(string $prefix): void;
}

final class LanyardServiceProvider extends \Spatie\LaravelPackageTools\PackageServiceProvider
{
    public function configurePackage(\Spatie\LaravelPackageTools\Package $package): void;
    public function packageBooted(): void;
    public function packageRegistered(): void;
}

final class Scopes
{
    public function __construct(array $scopes);
    public function add(array $scopes): void;
    public function description(string $name): string;
    public function has(string $name): bool;
    public function names(): array;
}

final readonly class Tables
{
    public readonly string $prefix;
    public function __construct(string $prefix);
    public function name(string $name): string;
}
```

```php
namespace Lanyard\Models;

class AccessToken extends \Illuminate\Database\Eloquent\Model
{
    public $incrementing;
    public function getTable(): string;
    public function isForAUser(): bool;
}

class AuthCode extends \Illuminate\Database\Eloquent\Model
{
    public $incrementing;
    public $timestamps;
    public function getTable(): string;
}

class Client extends \Illuminate\Database\Eloquent\Model
{
    public $incrementing;
    public function acceptsSecret(\Illuminate\Contracts\Hashing\Hasher $hasher, \Psr\Clock\ClockInterface $clock, string $secret): bool;
    public function confidential(): bool;
    public function getTable(): string;
    public function handlesGrant(string $grantType): bool;
    public function hasScope(string $scope): bool;
    public function metadataDocumentHost(): ?string;
    public function requiresPkce(): bool;
    public function secretsDigest(): string;
    public function subjectSector(): string;
    public function workingSecrets(\DateTimeInterface $at): array;
}

class RefreshToken extends \Illuminate\Database\Eloquent\Model
{
    public $incrementing;
    public $timestamps;
    public function getTable(): string;
}

class SignalSender extends \Illuminate\Database\Eloquent\Model
{
    public function client(): \Illuminate\Database\Eloquent\Relations\BelongsTo;
    public function getTable(): string;
}

class SigningKey extends \Illuminate\Database\Eloquent\Model
{
    public $incrementing;
    public function getTable(): string;
    public function jwk(): array;
}

class Stream extends \Illuminate\Database\Eloquent\Model
{
    public const string COMPLEX = 'complex';
    public const string DISABLED = 'disabled';
    public const string ENABLED = 'enabled';
    public const string ISS_SUB = 'iss_sub';
    public const string OPERATOR = 'operator';
    public const string PAUSED = 'paused';
    public const string POLL = 'urn:ietf:rfc:8936';
    public const string PUSH = 'urn:ietf:rfc:8935';
    public const string RECEIVER = 'receiver';
    public $incrementing;
    public function getTable(): string;
    public static function revokesSessionsAt(\Lanyard\Models\Client $client): bool;
}
```

```php
namespace Lanyard\OAuth;

final readonly class Revocations
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock);
    public function accessToken(string $tokenId): void;
    public function accessTokenAt(\Lanyard\Models\Client $client, string $tokenId): void;
    public function allAt(\Lanyard\Models\Client $client): void;
    public function chainAt(\Lanyard\Models\Client $client, string $refreshTokenId): void;
    public function clientTokensAt(\Lanyard\Models\Client $client): void;
    public function codes(\Illuminate\Database\Eloquent\Builder $codes): int;
    public function holdersAt(\Lanyard\Models\Client $client): \Illuminate\Database\Query\Builder;
    public function ofAgent(string $userId, \Lanyard\Models\Client $client): void;
    public function ofChain(string $chainId): void;
    public function ofCode(string $codeId): void;
    public function ofPerson(string $userId): void;
    public function ofPersonAt(string $userId, \Lanyard\Models\Client $client): void;
    public function ofResources(array $resources): void;
    public function ofSessions(\Illuminate\Support\Collection $sessionIds): void;
    public function refreshToken(string $tokenId): void;
    public function refreshTokensAt(\Lanyard\Models\Client $client): void;
}
```

```php
namespace Lanyard\People;

final readonly class Offboarding
{
    public function __construct(\Lanyard\Contracts\People $people, \Lanyard\Contracts\HostSessions $sessions, \Lanyard\OAuth\Revocations $revocations, \Lanyard\Access\Members $members, \Lanyard\Access\Assignments $assignments, \Lanyard\Consent\Consents $consents, \Lanyard\Admin\AdminRoles $roles, \Lanyard\Access\AccessRequests $requests, \Illuminate\Contracts\Events\Dispatcher $events);
    public function offboard(string $userId, ?string $actorId, string $reason): void;
}
```

```php
namespace Lanyard\Reports;

final readonly class AppUsage
{
    public const int ACTIVE_DAYS = 30;
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock);
    public function perClient(): array;
}

final readonly class ClientUsage
{
    public readonly int $active;
    public readonly string $clientId;
    public readonly \DateTimeImmutable $firstSignInAt;
    public readonly \DateTimeImmutable $lastSignInAt;
    public readonly int $people;
    public function __construct(string $clientId, int $people, \DateTimeImmutable $firstSignInAt, \DateTimeImmutable $lastSignInAt, int $active);
}
```

```php
namespace Lanyard\SecurityEvents;

enum LogoutDeliveryState: string
{
    case Pending = 'pending';
    case Failed = 'failed';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
}

class PushSecurityEvent implements \Illuminate\Contracts\Queue\ShouldQueue
{
    public const int ATTEMPTS = 7;
    public const array BACKOFF = [10, 60, 300, 900, 3600, 3600];
    public const int MAX_ANSWER_BYTES = 4096;
    public const int WITHIN_SECONDS = 10800;
    public $afterCommit;
    public $chainCatchCallbacks;
    public $chainConnection;
    public $chainQueue;
    public $chained;
    public $connection;
    public $debounceOwner;
    public $deduplicator;
    public $delay;
    public readonly int $deliveryId;
    public $job;
    public $messageGroup;
    public $middleware;
    public $queue;
    public readonly \DateTimeImmutable $retryUntil;
    public int $timeout;
    public $uniqueLockOwner;
    public function __construct(int $deliveryId, \DateTimeImmutable $retryUntil);
    public function afterCommit();
    public function allOnConnection($connection);
    public function allOnQueue($queue);
    public function appendToChain($job);
    public function assertDeleted();
    public function assertDoesntHaveChain();
    public function assertFailed();
    public function assertFailedWith($exception);
    public function assertHasChain($expectedChain);
    public function assertNotDeleted();
    public function assertNotFailed();
    public function assertNotReleased();
    public function assertReleased($delay = null);
    public function attempts();
    public function beforeCommit();
    public function chain($chain);
    public function delay($delay);
    public function delete();
    public function dispatchNextJobInChain();
    public function fail($exception = null);
    public static function holdsBack(\Illuminate\Cache\RateLimiter $limiter, string $clientId): bool;
    public function invokeChainCatchCallbacks($e);
    public function onConnection($connection);
    public function onGroup($group);
    public function onQueue($queue);
    public function prependToChain($job);
    public function release($delay = 0);
    public function releaseUsingBackoff();
    public function setJob(\Illuminate\Contracts\Queue\Job $job);
    public function through($middleware);
    public static function waitAfter(\stdClass $delivery, ?\Illuminate\Http\Client\Response $response, \Psr\Clock\ClockInterface $clock): ?int;
    public function withDeduplicator($deduplicator);
    public function withFakeQueueInteractions();
    public function withoutDelay();
}

final readonly class SecurityEvents
{
    public const string ACCESS_REMOVED = 'access.removed';
    public const string ASSURANCE_CHANGED = 'assurance.changed';
    public const string CLIENT_RETIRED = 'client.retired';
    public const string CLIENT_TARGET = 'client';
    public const string CONSENT_WITHDRAWN = 'consent.withdrawn';
    public const string CREDENTIAL_CHANGED = 'credential.changed';
    public const string GRANT_TARGET = 'grant';
    public const string MINIMUM_RAISED = 'minimum.raised';
    public const string SESSION_ENDED = 'session.ended';
    public const string SESSION_TARGET = 'session';
    public const string SIGNAL_RECEIVED = 'signal.received';
    public const string STREAM_TARGET = 'stream';
    public const string STREAM_VERIFICATION = 'stream.verification';
    public const string USER_TARGET = 'user';
    public function accessRemoved(string $userId, \Lanyard\Models\Client $client): void;
    public function clientRetired(\Lanyard\Models\Client $client): void;
    public function consentWithdrawn(string $userId, \Lanyard\Models\Client $client): void;
    public function credentialChanged(string $userId, string $credentialType, string $changeType): void;
    public function levelTold(string $clientId, array $context): void;
    public function minimumRaised(string $userId, \Lanyard\Models\Client $client): void;
    public function prune(\DateTimeInterface $occurredBefore): int;
    public function sessionsEnded(\Illuminate\Support\Collection $sessionIds): array;
    public function signalReceived(?string $userId, ?string $senderClientId, bool $signsOut): void;
    public function verificationRequested(\Lanyard\Models\Stream $stream, ?string $state): void;
}

final readonly class SsfDeliveries
{
    public const array CHANNELS = ['ssf_push', 'ssf_poll'];
    public const int MAX_AGE_HOURS = 24;
    public const int MAX_EVENTS = 100;
    public const string POLL = 'ssf_poll';
    public const string PUSH = 'ssf_push';
    public const string VERIFICATION = 'https://schemas.openid.net/secevent/ssf/event-type/verification';
    public function attempt(\stdClass $delivery): ?\stdClass;
    public function cancelOwedTo(string $clientId): void;
    public function delivered(\stdClass $delivery, int $status): void;
    public function enqueue(string $eventId, string $eventType, iterable $recipients, array $claims = []): array;
    public function fail(\stdClass $delivery, ?int $status, string $error): void;
    public function failed(array $ids = [], ?string $clientId = null): \Illuminate\Support\Collection;
    public function pending(int $id): ?\stdClass;
    public function poll(\Lanyard\Models\Stream $stream, array $ack, array $setErrs, int $max): array;
    public function retry(\Illuminate\Support\Collection $ids): int;
    public function retryLater(\stdClass $delivery, int $seconds, ?int $status, string $error): void;
    public function sweep(): void;
    public function verify(string $eventId, \Lanyard\Models\Stream $stream, ?string $state): void;
}

final readonly class Streams
{
    public const string ASSURANCE_LEVEL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/assurance-level-change';
    public const string CREDENTIAL_CHANGE = 'https://schemas.openid.net/secevent/caep/event-type/credential-change';
    public const array EVENTS = ['https://schemas.openid.net/secevent/caep/event-type/session-revoked', 'https://schemas.openid.net/secevent/caep/event-type/credential-change', 'https://schemas.openid.net/secevent/caep/event-type/assurance-level-change'];
    public const array SCOPES = ['ssf.read' => 'Read its security event stream', 'ssf.manage' => 'Set up and remove its security event stream'];
    public const string SESSION_REVOKED = 'https://schemas.openid.net/secevent/caep/event-type/session-revoked';
    public function checkMayHaveOne(\Lanyard\Models\Client $client): void;
    public function create(\Lanyard\Models\Client $client, string $deliveryMethod, ?string $endpointUrl, ?string $authorizationHeader, array $eventsRequested, ?\Lanyard\Models\AccessToken $madeWith = null): ?\Lanyard\Models\Stream;
    public function of(\Lanyard\Models\Client $client): ?\Lanyard\Models\Stream;
    public function remove(\Lanyard\Models\Client $client, ?string $actorId = null): void;
    public function setByOperator(\Lanyard\Models\Client $client, string $deliveryMethod, ?string $endpointUrl, ?string $actorId = null): \Lanyard\Models\Stream;
    public function setSubjectFormat(\Lanyard\Models\Client $client, string $subjectFormat, ?string $actorId = null): void;
}
```

```php
namespace Lanyard\Sessions;

final readonly class HostSession
{
    public readonly int $authenticatedAt;
    public readonly string $handle;
    public function __construct(string $handle, int $authenticatedAt);
}

final readonly class IdpSessions
{
    public function ended(iterable $handles): void;
    public function endedByHash(iterable $hashes): void;
    public function everyoneSignedOut(int $at): void;
    public static function hashOf(string $handle): string;
    public function isLive(string $id): bool;
    public function moved(string $fromHandle, string $toHandle): void;
    public function of(\Lanyard\Sessions\HostSession $session): string;
    public function prune(\DateTimeInterface $endedBefore): int;
    public function sid(string $id, string $clientId, string $sub): string;
    public function sidMatches(string $handle, string $clientId, string $sid): bool;
    public function sweep(): void;
}
```

```php
namespace Lanyard\Signals;

final readonly class Effects
{
    public const string ACCOUNT_DISABLED = 'https://schemas.openid.net/secevent/risc/event-type/account-disabled';
    public const string CREDENTIAL_COMPROMISE = 'https://schemas.openid.net/secevent/risc/event-type/credential-compromise';
    public const string SESSION_REVOKED = 'https://schemas.openid.net/secevent/caep/event-type/session-revoked';
    public const string VERIFICATION = 'https://schemas.openid.net/secevent/ssf/event-type/verification';
    public function __construct(\Lanyard\Contracts\HostSessions $host, \Lanyard\OAuth\Revocations $revocations);
    public function apply(string $type, string $userId): void;
    public function describe(string $type): string;
    public function signsOut(string $type): bool;
}

final readonly class Senders
{
    public const array SETTINGS = ['jwks_uri', 'jwks', 'event_types', 'client_id', 'email_subjects'];
    public function all(): \Illuminate\Database\Eloquent\Collection;
    public function named(string $issuer): \Lanyard\Models\SignalSender;
    public function remove(string $issuer, ?string $actorId = null): void;
    public function save(string $issuer, array $settings, ?string $actorId = null): \Lanyard\Models\SignalSender;
}
```

```php
namespace Lanyard\Signing;

final class NoCurrentSigningKey extends \RuntimeException
{
}

final class RotationTooSoon extends \RuntimeException
{
    public readonly \Carbon\CarbonImmutable $nextPublishedAt;
    public readonly \Carbon\CarbonImmutable $rotatableAt;
    public function __construct(\Carbon\CarbonImmutable $nextPublishedAt, int $cachedForSeconds);
}

enum SigningKeyState: string
{
    case Next = 'next';
    case Current = 'current';
    case Retired = 'retired';
}

class SigningKeys
{
    public function current(): \Lanyard\Models\SigningKey;
    public function published(): \Illuminate\Database\Eloquent\Collection;
    public function revoke(string $kid, ?string $actorId = null): void;
    public function rotate(?string $actorId = null): void;
    public function rotateUnlessTooSoon(?string $actorId = null): void;
}
```

```php
namespace Lanyard\Subjects;

final readonly class Subjects
{
    public function __construct(\Illuminate\Database\DatabaseManager $db, \Lanyard\Tables $tables, \Psr\Clock\ClockInterface $clock, \Lanyard\Access\Access $access, \Lanyard\Admin\AdminRoles $adminRoles);
    public function existing(\Lanyard\Models\Client $client, \Illuminate\Contracts\Auth\Authenticatable $user): ?string;
    public function forget(string $userId): void;
    public function grant(\Lanyard\Models\Client $client, \Illuminate\Contracts\Auth\Authenticatable $user, array $scopes = []): string;
    public function matches(\Lanyard\Models\Client $client, \Illuminate\Contracts\Auth\Authenticatable $user, string $sub): bool;
    public function of(\Lanyard\Models\Client $client, \Illuminate\Contracts\Auth\Authenticatable $user): string;
    public function userOf(string $clientId, string $sub): ?string;
}
```

```php
namespace Lanyard\Support;

final class UtcDateTime implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public function get(\Illuminate\Database\Eloquent\Model $model, string $key, mixed $value, array $attributes): ?\Illuminate\Support\Carbon;
    public static function now(\Psr\Clock\ClockInterface $clock): \DateTimeImmutable;
    public static function of(\DateTimeInterface $at): \DateTimeImmutable;
    public static function parse(string $stored): \DateTimeImmutable;
    public function set(\Illuminate\Database\Eloquent\Model $model, string $key, mixed $value, array $attributes): ?string;
}
```

```php
namespace Lanyard\Testing;

final class FakeHost implements \Lanyard\Contracts\Assurance, \Lanyard\Contracts\HostSessions
{
    public const string LOGIN_PATH = '/fake-host/login';
    public const string STEP_UP_PATH = '/fake-host/step-up';
    public function __construct(\Illuminate\Contracts\Auth\Factory $auth, \Illuminate\Contracts\Config\Repository $config, \Psr\Clock\ClockInterface $clock, \Illuminate\Routing\Redirector $redirector, \Illuminate\Session\SessionManager $session, ?\Closure $idpSessions = null);
    public function context(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): \Lanyard\Assurance\AuthenticationContext;
    public function current(\Illuminate\Http\Request $request): ?\Lanyard\Sessions\HostSession;
    public function endTheHostsWay(): void;
    public function isLive(string $handle, int $now): bool;
    public function lapse(): void;
    public function levels(): array;
    public function meets(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): bool;
    public function move(): void;
    public function raise(string $acr): void;
    public function signIn(\Illuminate\Contracts\Auth\Authenticatable $user, string $acr = 'low', array $amr = ['pwd']): void;
    public function signOut(\Illuminate\Http\Request $request): void;
    public function signOutEverywhere(string $userId): void;
    public function stepUp(\Illuminate\Http\Request $request, \Lanyard\Assurance\AssuranceRequirement $requirement): ?\Symfony\Component\HttpFoundation\Response;
}

final class FakeHostServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function boot(): void;
    public function register(): void;
}

trait ProtocolConformance
{
    abstract protected function answerStepUp(\Illuminate\Testing\TestResponse $challenge): \Illuminate\Testing\TestResponse;
    abstract protected function changePasswordTheHostsWay(\Illuminate\Contracts\Auth\Authenticatable $user): void;
    abstract protected function endHostSessionTheHostsWay(): void;
    abstract protected function lanyardUser(): \Illuminate\Contracts\Auth\Authenticatable;
    abstract protected function lapseHostSession(): void;
    abstract protected function moveHostSession(): void;
    protected function setUpProtocolConformance(): void;
    abstract protected function signInAt(\Illuminate\Contracts\Auth\Authenticatable $user, string $acr): void;
    public function test_a_client_minimum_above_the_session_gets_the_hosts_page_whatever_the_app_asks(): void;
    public function test_a_code_redeemed_after_its_session_ended_gets_invalid_grant_and_its_token_is_revoked(): void;
    public function test_a_code_redeemed_twice_revokes_what_it_gave(): void;
    public function test_a_group_minimum_above_the_session_gets_its_members_the_hosts_page_at_any_app(): void;
    public function test_a_minimum_the_host_doesnt_declare_answers_a_sign_in_with_access_denied(): void;
    public function test_a_minimum_the_host_doesnt_declare_is_refused_naming_the_level_and_the_hosts_levels(): void;
    public function test_a_moved_session_keeps_its_sid_and_its_end_still_reaches_every_app(): void;
    public function test_a_password_changed_the_hosts_way_sends_credential_change_to_the_app_with_a_stream(): void;
    public function test_a_public_app_on_this_device_gets_the_consent_page_with_consent_remembered(): void;
    public function test_a_received_compromise_signal_sends_session_revoked_to_apps_with_a_stream(): void;
    public function test_a_received_credential_compromise_signal_ends_the_persons_host_session(): void;
    public function test_a_replayed_refresh_token_revokes_its_chain(): void;
    public function test_a_requestable_apps_page_offers_the_form_and_once_approved_the_person_gets_a_code(): void;
    public function test_a_silent_guest_gets_login_required_with_the_issuer_and_state(): void;
    public function test_a_silent_request_from_an_unassigned_person_gets_access_denied_with_the_issuer_and_state(): void;
    public function test_a_third_party_app_gets_the_consent_page_and_once_approved_a_code(): void;
    public function test_access_removed_between_the_code_and_the_token_gets_invalid_grant_and_its_token_is_revoked(): void;
    public function test_access_that_expires_signs_the_person_out_of_that_app_alone_at_the_sweep_and_keeps_their_session(): void;
    public function test_access_through_a_group_gives_a_code(): void;
    public function test_acr_values_above_the_session_get_the_hosts_page_and_then_a_code_at_that_level(): void;
    public function test_an_ended_session_revokes_its_refresh_tokens(): void;
    public function test_an_ended_session_sends_session_revoked_with_its_sid_to_the_app_with_a_stream(): void;
    public function test_an_essential_acr_the_host_doesnt_list_gets_access_denied(): void;
    public function test_an_unassigned_person_gets_the_no_access_page_and_no_code(): void;
    public function test_an_unassigned_person_short_of_the_requirement_gets_the_no_access_page_not_a_sign_in_or_step_up(): void;
    public function test_discovery_lists_the_groups_scope_and_claim(): void;
    public function test_losing_access_at_the_resources_app_makes_introspection_inactive_and_the_refresh_fail(): void;
    public function test_max_age_past_the_last_verification_gets_the_hosts_page_and_then_a_fresh_auth_time(): void;
    public function test_prompt_login_asks_again_right_after_signing_in(): void;
    public function test_prompt_none_that_needs_a_step_up_gets_login_required_and_shows_nothing(): void;
    public function test_prompt_none_that_needs_a_step_up_leaves_nothing_to_come_back_to(): void;
    public function test_removing_access_signs_the_person_out_of_that_app_alone_and_keeps_their_session(): void;
    public function test_rp_initiated_logout_with_this_sessions_hint_signs_out_the_hosts_way(): void;
    public function test_rp_initiated_logout_without_a_hint_asks_and_the_answer_signs_out_the_hosts_way(): void;
    public function test_signing_out_everywhere_ends_each_of_the_persons_sessions_and_tells_each_app_once(): void;
    public function test_the_code_flow_gives_an_id_token_that_verifies_with_the_hosts_assurance(): void;
    public function test_the_hosts_own_sign_out_revokes_the_tokens_and_tells_each_app_once(): void;
    public function test_the_id_token_carries_a_claim_the_app_maps_to_the_hosts_user_model(): void;
    public function test_the_sweep_ends_a_lapsed_session_and_leaves_a_live_one_alone(): void;
    public function test_userinfo_answers_the_same_subject_and_refuses_an_id_token(): void;
    public function test_userinfo_refuses_a_token_whose_person_lost_access(): void;
    public function test_with_the_groups_scope_userinfo_lists_the_persons_groups_the_app_may_see(): void;
    public function test_withdrawing_an_agent_revokes_its_tokens_and_chain(): void;
}
```

### Configuration: `config/lanyard.php`

| Key | Default | Environment variables |
|---|---|---|
| `lanyard.issuer` | `''` | `LANYARD_ISSUER`, `APP_URL` |
| `lanyard.secrets` | `null` | `LANYARD_SECRETS` |
| `lanyard.ca_bundle` | `null` | `LANYARD_CA_BUNDLE` |
| `lanyard.minimum_acr` | `null` | `LANYARD_MINIMUM_ACR` |
| `lanyard.table_prefix` | `'lanyard_'` |  |
| `lanyard.run_migrations` | `true` |  |
| `lanyard.routes.prefix` | `'oidc'` |  |
| `lanyard.routes.middleware` | `['web']` |  |
| `lanyard.guard` | `'web'` |  |
| `lanyard.views.logout` | `'lanyard::logout'` |  |
| `lanyard.views.error` | `'lanyard::error'` |  |
| `lanyard.views.no_access` | `'lanyard::no-access'` |  |
| `lanyard.views.consent` | `'lanyard::consent'` |  |
| `lanyard.interactions.frontend` | `null` |  |
| `lanyard.launcher_path` | `'/dashboard'` |  |
| `lanyard.agents_path` | `'/agents'` | `LANYARD_AGENTS_PATH` |
| `lanyard.scopes.openid` | `'Sign you in'` |  |
| `lanyard.scopes.email` | `'See your email address'` |  |
| `lanyard.scopes.profile` | `'See your name'` |  |
| `lanyard.claims` | `null` |  |
| `lanyard.adapter.sessions` | `null` |  |
| `lanyard.adapter.assurance` | `null` |  |
| `lanyard.adapter.people` | `null` |  |
| `lanyard.signing_keys.retired_retention_hours` | `168` | `LANYARD_RETIRED_KEY_RETENTION_HOURS` |
| `lanyard.id_token_ttl` | `300` |  |
| `lanyard.logout_token_ttl` | `120` |  |
| `lanyard.previous_secret_max_hours` | `168` |  |
| `lanyard.refresh_tokens.ttl` | `1209600` | `LANYARD_REFRESH_TOKEN_TTL` |
| `lanyard.audit.keep_for` | `365` |  |
| `lanyard.admin.max_activation` | `240` |  |
| `lanyard.admin.standing_roles` | `false` | `LANYARD_ADMIN_STANDING_ROLES` |
| `lanyard.signals.max_age` | `86400` | `LANYARD_SIGNALS_MAX_AGE` |
| `lanyard.rate_limits.token_per_minute` | `600` |  |
| `lanyard.rate_limits.userinfo_per_minute` | `600` |  |
| `lanyard.rate_limits.userinfo_per_token_per_minute` | `60` |  |
| `lanyard.rate_limits.failed_authentication_per_minute` | `20` |  |
| `lanyard.rate_limits.access_requests_per_person_per_hour` | `10` |  |
| `lanyard.rate_limits.signals_per_address_per_minute` | `120` |  |
| `lanyard.rate_limits.signals_per_sender_per_minute` | `60` |  |
| `lanyard.rate_limits.introspection_per_minute` | `600` |  |
| `lanyard.rate_limits.metadata_document_fetches_per_address_per_minute` | `30` |  |
| `lanyard.queue.connection` | `null` | `LANYARD_QUEUE_CONNECTION` |
| `lanyard.queue.name` | `null` | `LANYARD_QUEUE` |
| `lanyard.schedule` | `true` |  |
| `lanyard.client_metadata_documents.enabled` | `false` | `LANYARD_CLIENT_METADATA_DOCUMENTS` |
| `lanyard.client_metadata_documents.allowed_hosts` | `[]` | `LANYARD_CLIENT_METADATA_DOCUMENT_HOSTS` |
| `lanyard.client_metadata_documents.min_cache_seconds` | `300` | `LANYARD_CLIENT_METADATA_DOCUMENT_MIN_CACHE` |
| `lanyard.client_metadata_documents.max_cache_seconds` | `3600` | `LANYARD_CLIENT_METADATA_DOCUMENT_MAX_CACHE` |
| `lanyard.cross_site_refusal.enabled` | `true` |  |
| `lanyard.cross_site_refusal.group` | `'web'` |  |
| `lanyard.cross_site_refusal.except` | `[]` |  |

### Routes

| Name | Method | Path | With |
|---|---|---|---|
| `lanyard.discovery` | GET | `/.well-known/openid-configuration` |  |
| `lanyard.oauth-authorization-server` | GET | `/.well-known/oauth-authorization-server` |  |
|  | POST | `/oidc/authorize` |  |
|  | POST | `/oidc/logout` |  |
| `lanyard.jwks` | GET | `/oidc/jwks` |  |
| `lanyard.token` | POST | `/oidc/token` |  |
| `lanyard.revoke` | POST | `/oidc/revoke` |  |
| `lanyard.signals` | POST | `/oidc/signals` |  |
| `lanyard.userinfo` | GET, POST | `/oidc/userinfo` |  |
| `lanyard.introspect` | POST | `/oidc/introspect` |  |
| `lanyard.authorize` | GET | `/oidc/authorize` |  |
| `lanyard.logout` | GET | `/oidc/logout` |  |
| `lanyard.logout.confirm` | POST | `/oidc/logout/confirm` |  |
| `lanyard.access-requests` | POST | `/oidc/access-requests` |  |
| `lanyard.consent` | POST | `/oidc/consent` |  |
| `lanyard.agents.revoke` | POST | `/oidc/agents/revoke` |  |
| `lanyard.ssf-configuration` | GET | `/.well-known/ssf-configuration` |  |
| `lanyard.ssf.stream.read` | GET | `/oidc/ssf/stream` |  |
| `lanyard.ssf.stream.create` | POST | `/oidc/ssf/stream` |  |
| `lanyard.ssf.stream.delete` | DELETE | `/oidc/ssf/stream` |  |
| `lanyard.ssf.status` | GET | `/oidc/ssf/status` |  |
| `lanyard.ssf.verify` | POST | `/oidc/ssf/verify` |  |
| `lanyard.ssf.poll` | POST | `/oidc/ssf/poll` |  |
| `lanyard.interactions.show` | GET | `/oidc/interactions/{kind}/{handle}` | `lanyard.interactions.frontend` |
| `lanyard.interactions.decide` | POST | `/oidc/interactions/{kind}/{handle}` | `lanyard.interactions.frontend` |

### Commands

```text
lanyard:access-requests [--by [BY]] [--expires [EXPIRES]] [--reason [REASON]] [--] <action> [<id>]
lanyard:admin [--group [GROUP]] [--client [CLIENT]] [--] <action> [<person> [<role>]]
lanyard:apply-minimum
lanyard:assign [--group [GROUP]] [--person [PERSON]] [--expires [EXPIRES]] [--] <action> <client-id>
lanyard:break-glass [--reason [REASON]] [--] <person>
lanyard:client [--redirect-uri [REDIRECT-URI]] [--post-logout-redirect-uri [POST-LOGOUT-REDIRECT-URI]] [--backchannel-logout-uri [BACKCHANNEL-LOGOUT-URI]] [--scope [SCOPE]] [--client-credentials] [--sector [SECTOR]] [--id [ID]] [--secret [SECRET]] [--pkce-optional] [--public] [--keep-previous-secret-for [KEEP-PREVIOUS-SECRET-FOR]] [--access [ACCESS]] [--requestable] [--not-requestable] [--min-acr [MIN-ACR]] [--claim [CLAIM]] [--claim-groups [CLAIM-GROUPS]] [--initiate-login-uri [INITIATE-LOGIN-URI]] [--refresh-tokens] [--no-refresh-tokens] [--resource [RESOURCE]] [--third-party] [--first-party] [--] <name>
lanyard:client-settings [--access [ACCESS]] [--requestable] [--not-requestable] [--min-acr [MIN-ACR]] [--apply-now] [--claim [CLAIM]] [--claim-groups [CLAIM-GROUPS]] [--initiate-login-uri [INITIATE-LOGIN-URI]] [--refresh-tokens] [--no-refresh-tokens] [--ssf-push [SSF-PUSH]] [--ssf-poll] [--ssf [SSF]] [--ssf-subjects [SSF-SUBJECTS]] [--resource [RESOURCE]] [--third-party] [--first-party] [--] <client-id>
lanyard:deliveries [--client [CLIENT]] [--retry] [--] [<id>...]
lanyard:group [--display-name [DISPLAY-NAME]] [--min-acr [MIN-ACR]] [--apply-now] [--] <action> [<name>]
lanyard:keys:revoke <kid>
lanyard:keys:rotate [--if-missing] [--unless-too-soon]
lanyard:member [--expires [EXPIRES]] [--] <action> <group> [<person>]
lanyard:prune [--hours [HOURS]]
lanyard:purge [--expired] [--hours [HOURS]]
lanyard:signal-sender [--jwks-uri [JWKS-URI]] [--jwks [JWKS]] [--event [EVENT]] [--client [CLIENT]] [--email-subjects] [--no-email-subjects] [--] <action> [<issuer>]
lanyard:sweep
```

### Tables

#### `lanyard_access_requests`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `reason` | `varchar` | yes |  |
| `state` | `varchar` | no | `'pending'` |
| `decided_by` | `varchar` | yes |  |
| `decided_at` | `datetime` | yes |  |
| `decision_reason` | `varchar` | yes |  |
| `access_expires_at` | `datetime` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_access_requests_client_id_state_index`: `client_id`, `state`
- Index `lanyard_access_requests_user_id_client_id_index`: `user_id`, `client_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_access_review_items`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `review_id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `last_sign_in_at` | `datetime` | yes |  |
| `last_sign_in_client_id` | `varchar` | yes |  |
| `decision` | `varchar` | yes |  |
| `decided_by` | `varchar` | yes |  |
| `decided_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_access_review_items_review_id_user_id_unique`: `review_id`, `user_id`
- Index `lanyard_access_review_items_user_id_index`: `user_id`
- Foreign key `review_id` to `lanyard_access_reviews` (`id`), on delete cascade

#### `lanyard_access_reviews`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `group_id` | `integer` | yes |  |
| `client_id` | `varchar` | yes |  |
| `started_by` | `varchar` | yes |  |
| `started_at` | `datetime` | no |  |
| `deadline` | `datetime` | no |  |

- Primary key: `id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade
- Foreign key `group_id` to `lanyard_groups` (`id`), on delete cascade

#### `lanyard_access_tokens`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `user_id` | `varchar` | yes |  |
| `client_id` | `varchar` | no |  |
| `scopes` | `text` | no |  |
| `revoked` | `tinyint(1)` | no |  |
| `expires_at` | `datetime` | no |  |
| `idp_session_id` | `varchar` | yes |  |
| `auth_code_id` | `varchar` | yes |  |
| `claims_request` | `text` | yes |  |
| `resource` | `varchar` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_access_tokens_auth_code_id_index`: `auth_code_id`
- Index `lanyard_access_tokens_client_id_index`: `client_id`
- Index `lanyard_access_tokens_idp_session_id_index`: `idp_session_id`
- Index `lanyard_access_tokens_resource_index`: `resource`
- Index `lanyard_access_tokens_user_id_index`: `user_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_admin_roles`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `role` | `varchar` | no |  |
| `scope_type` | `varchar` | no |  |
| `scope_id` | `varchar` | no | `''` |
| `granted_by` | `varchar` | yes |  |
| `activated_at` | `datetime` | yes |  |
| `active_until` | `datetime` | yes |  |
| `active_reason` | `text` | yes |  |
| `break_glass` | `tinyint(1)` | no | `'0'` |
| `created_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_admin_roles_active_until_index`: `active_until`
- Unique index `lanyard_admin_roles_user_id_role_scope_type_scope_id_unique`: `user_id`, `role`, `scope_type`, `scope_id`

#### `lanyard_audit_events`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `occurred_at` | `datetime` | no |  |
| `actor_id` | `varchar` | yes |  |
| `action` | `varchar` | no |  |
| `user_id` | `varchar` | yes |  |
| `client_id` | `varchar` | yes |  |
| `group_id` | `integer` | yes |  |
| `details` | `text` | no |  |
| `reason` | `text` | yes |  |

- Primary key: `id`
- Index `lanyard_audit_events_action_id_index`: `action`, `id`
- Index `lanyard_audit_events_actor_id_id_index`: `actor_id`, `id`
- Index `lanyard_audit_events_client_id_id_index`: `client_id`, `id`
- Index `lanyard_audit_events_group_id_id_index`: `group_id`, `id`
- Index `lanyard_audit_events_occurred_at_index`: `occurred_at`
- Index `lanyard_audit_events_user_id_id_index`: `user_id`, `id`

#### `lanyard_auth_codes`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `user_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `scopes` | `text` | no |  |
| `revoked` | `tinyint(1)` | no |  |
| `expires_at` | `datetime` | no |  |
| `context` | `text` | yes |  |
| `resource` | `varchar` | yes |  |

- Primary key: `id`
- Index `lanyard_auth_codes_user_id_index`: `user_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_client_assignments`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `client_id` | `varchar` | no |  |
| `group_id` | `integer` | yes |  |
| `user_id` | `varchar` | yes |  |
| `expires_at` | `datetime` | yes |  |
| `ended_at` | `datetime` | yes |  |
| `requested_by` | `varchar` | yes |  |
| `approved_by` | `varchar` | yes |  |
| `created_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_client_assignments_client_id_group_id_unique`: `client_id`, `group_id`
- Unique index `lanyard_client_assignments_client_id_user_id_unique`: `client_id`, `user_id`
- Index `lanyard_client_assignments_ended_at_expires_at_index`: `ended_at`, `expires_at`
- Index `lanyard_client_assignments_group_id_index`: `group_id`
- Index `lanyard_client_assignments_user_id_index`: `user_id`
- Foreign key `group_id` to `lanyard_groups` (`id`), on delete cascade
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_client_claim_groups`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `client_id` | `varchar` | no |  |
| `group_id` | `integer` | no |  |

- Primary key: `id`
- Unique index `lanyard_client_claim_groups_client_id_group_id_unique`: `client_id`, `group_id`
- Index `lanyard_client_claim_groups_group_id_index`: `group_id`
- Foreign key `group_id` to `lanyard_groups` (`id`), on delete cascade
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_client_resources`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `client_id` | `varchar` | no |  |
| `resource` | `varchar` | no |  |

- Primary key: `id`
- Index `lanyard_client_resources_client_id_index`: `client_id`
- Unique index `lanyard_client_resources_resource_unique`: `resource`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_clients`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `name` | `varchar` | no |  |
| `secret` | `varchar` | yes |  |
| `previous_secret` | `varchar` | yes |  |
| `previous_secret_expires_at` | `datetime` | yes |  |
| `redirect_uris` | `text` | no |  |
| `post_logout_redirect_uris` | `text` | no |  |
| `backchannel_logout_uri` | `varchar` | yes |  |
| `grant_types` | `text` | no |  |
| `scopes` | `text` | no |  |
| `sector` | `varchar` | yes |  |
| `require_pkce` | `tinyint(1)` | no | `'1'` |
| `revoked` | `tinyint(1)` | no | `'0'` |
| `access` | `varchar` | no | `'assigned'` |
| `requestable` | `tinyint(1)` | no | `'0'` |
| `min_acr` | `varchar` | yes |  |
| `claim_map` | `text` | yes |  |
| `claim_groups_named` | `tinyint(1)` | no | `'0'` |
| `initiate_login_uri` | `varchar` | yes |  |
| `first_party` | `tinyint(1)` | no | `'1'` |
| `metadata_document` | `tinyint(1)` | no | `'0'` |
| `metadata_document_fetched_at` | `datetime` | yes |  |
| `metadata_document_expires_at` | `datetime` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |
| `revoked_at` | `datetime` | yes |  |

- Primary key: `id`

#### `lanyard_consents`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `resource` | `varchar` | no | `''` |
| `scopes` | `text` | no |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_consents_client_id_index`: `client_id`
- Unique index `lanyard_consents_user_id_client_id_resource_unique`: `user_id`, `client_id`, `resource`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_event_deliveries`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `event_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `channel` | `varchar` | no |  |
| `session_client_id` | `integer` | yes |  |
| `stream_id` | `varchar` | yes |  |
| `jti` | `varchar` | yes |  |
| `token` | `text` | yes |  |
| `status` | `varchar` | no |  |
| `attempts` | `integer` | no | `'0'` |
| `next_attempt_at` | `datetime` | yes |  |
| `last_status` | `integer` | yes |  |
| `last_error` | `text` | yes |  |
| `delivered_at` | `datetime` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_event_deliveries_jti_unique`: `jti`
- Unique index `lanyard_event_deliveries_one_per_client`: `event_id`, `client_id`, `channel`, an expression
- Unique index `lanyard_event_deliveries_one_per_session_client`: `session_client_id`, `event_id`, `channel`
- Index `lanyard_event_deliveries_status_updated_at_index`: `status`, `updated_at`
- Foreign key `session_client_id` to `lanyard_session_clients` (`id`), on delete cascade
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade
- Foreign key `event_id` to `lanyard_security_events` (`id`), on delete cascade

#### `lanyard_grants`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `sub` | `varchar` | no |  |
| `scopes` | `text` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_grants_client_id_sub_unique`: `client_id`, `sub`
- Unique index `lanyard_grants_user_id_client_id_unique`: `user_id`, `client_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_group_members`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `group_id` | `integer` | no |  |
| `user_id` | `varchar` | no |  |
| `expires_at` | `datetime` | yes |  |
| `ended_at` | `datetime` | yes |  |
| `added_by` | `varchar` | yes |  |
| `created_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_group_members_ended_at_expires_at_index`: `ended_at`, `expires_at`
- Unique index `lanyard_group_members_group_id_user_id_unique`: `group_id`, `user_id`
- Index `lanyard_group_members_user_id_index`: `user_id`
- Foreign key `group_id` to `lanyard_groups` (`id`), on delete cascade

#### `lanyard_groups`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `name` | `varchar` | no |  |
| `display_name` | `varchar` | no |  |
| `min_acr` | `varchar` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_groups_name_unique`: `name`

#### `lanyard_received_signals`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `issuer` | `varchar` | no |  |
| `jti_hash` | `varchar` | no |  |
| `issued_at` | `datetime` | no |  |
| `received_at` | `datetime` | no |  |

- Primary key: `id`
- Index `lanyard_received_signals_issued_at_index`: `issued_at`
- Unique index `lanyard_received_signals_issuer_jti_hash_unique`: `issuer`, `jti_hash`

#### `lanyard_refresh_tokens`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `access_token_id` | `varchar` | no |  |
| `idp_session_id` | `varchar` | yes |  |
| `resource` | `varchar` | yes |  |
| `revoked` | `tinyint(1)` | no |  |
| `expires_at` | `datetime` | no |  |
| `chain_id` | `varchar` | yes |  |
| `client_id` | `varchar` | yes |  |
| `user_id` | `varchar` | yes |  |
| `scopes` | `text` | yes |  |
| `acr` | `varchar` | yes |  |
| `context` | `text` | yes |  |
| `used_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_refresh_tokens_access_token_id_index`: `access_token_id`
- Index `lanyard_refresh_tokens_chain_id_index`: `chain_id`
- Index `lanyard_refresh_tokens_client_id_index`: `client_id`
- Index `lanyard_refresh_tokens_idp_session_id_index`: `idp_session_id`
- Index `lanyard_refresh_tokens_resource_index`: `resource`
- Index `lanyard_refresh_tokens_user_id_index`: `user_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_security_events`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `type` | `varchar` | no |  |
| `target_type` | `varchar` | no |  |
| `idp_session_id` | `varchar` | yes |  |
| `user_id` | `varchar` | yes |  |
| `client_id` | `varchar` | yes |  |
| `stream_id` | `varchar` | yes |  |
| `txn` | `varchar` | no |  |
| `initiator` | `varchar` | yes |  |
| `reason` | `text` | yes |  |
| `occurred_at` | `datetime` | no |  |
| `created_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_security_events_idp_session_id_type_index`: `idp_session_id`, `type`
- Index `lanyard_security_events_occurred_at_index`: `occurred_at`

#### `lanyard_session_clients`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `idp_session_id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `sid` | `varchar` | no |  |
| `sub` | `varchar` | no |  |
| `acr` | `varchar` | yes |  |
| `security_event_id` | `varchar` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_session_clients_one_live`: `idp_session_id`, `client_id`, an expression
- Index `lanyard_session_clients_sid_index`: `sid`
- Foreign key `security_event_id` to `lanyard_security_events` (`id`), on delete cascade
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade
- Foreign key `idp_session_id` to `lanyard_sessions` (`id`), on delete cascade

#### `lanyard_sessions`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `handle_hash` | `varchar` | yes |  |
| `encrypted_handle` | `text` | yes |  |
| `authenticated_at` | `integer` | no |  |
| `ended_at` | `datetime` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_sessions_handle_hash_unique`: `handle_hash`

#### `lanyard_signal_senders`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `issuer` | `varchar` | no |  |
| `client_id` | `varchar` | yes |  |
| `jwks_uri` | `varchar` | yes |  |
| `jwks` | `text` | yes |  |
| `event_types` | `text` | no |  |
| `email_subjects` | `tinyint(1)` | no | `'0'` |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `lanyard_signal_senders_client_id_index`: `client_id`
- Unique index `lanyard_signal_senders_issuer_unique`: `issuer`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_signing_keys`

| Column | Type | Null | Default |
|---|---|---|---|
| `kid` | `varchar` | no |  |
| `state` | `varchar` | no |  |
| `public_key` | `text` | no |  |
| `private_key` | `text` | no |  |
| `retired_at` | `datetime` | yes |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `kid`
- Unique index `lanyard_signing_keys_one_current_one_next`: an expression
- Index `lanyard_signing_keys_state_index`: `state`

#### `lanyard_streams`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `varchar` | no |  |
| `client_id` | `varchar` | no |  |
| `delivery_method` | `varchar` | no |  |
| `endpoint_url` | `varchar` | yes |  |
| `authorization_header` | `text` | yes |  |
| `events_requested` | `text` | no |  |
| `events_delivered` | `text` | no |  |
| `subject_format` | `varchar` | no | `'complex'` |
| `status` | `varchar` | no | `'enabled'` |
| `status_reason` | `varchar` | yes |  |
| `created_by` | `varchar` | no |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_streams_client_id_unique`: `client_id`
- Foreign key `client_id` to `lanyard_clients` (`id`), on delete cascade

#### `lanyard_subjects`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `sector` | `varchar` | no |  |
| `user_id` | `varchar` | no |  |
| `sub` | `varchar` | no |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `lanyard_subjects_sector_sub_unique`: `sector`, `sub`
- Unique index `lanyard_subjects_sector_user_id_unique`: `sector`, `user_id`
- Index `lanyard_subjects_user_id_index`: `user_id`

### Stored and sent values

#### Audit actions

`account_unlocked`, `admin_role_activated`, `admin_role_ended`, `admin_role_granted`, `admin_role_revoked`, `assigned`, `assignment_expiry_set`, `audit_exported`, `break_glass_activated`, `claim_group_added`, `claim_group_removed`, `client_access_set`, `client_claim_mapped`, `client_minimum_set`, `client_registered`, `client_requestable_set`, `client_retired`, `client_secret_rotated`, `client_settings_changed`, `consent_given`, `consent_withdrawn`, `factors_reset`, `group_created`, `group_deleted`, `group_minimum_set`, `group_renamed`, `logout_delivered`, `logout_failed`, `member_added`, `member_expiry_set`, `member_removed`, `minimum_applied`, `person_enabled`, `person_invited`, `person_offboarded`, `refresh_token_reused`, `request_approved`, `request_denied`, `requested`, `review_decided`, `review_started`, `sessions_ended`, `signal_received`, `signal_sender_removed`, `signal_sender_saved`, `signed_in`, `signing_key_revoked`, `signing_key_rotated`, `stream_removed`, `stream_set`, `unassigned`

#### Audit export columns

`id`, `occurred_at`, `actor_id`, `action`, `user_id`, `client_id`, `group_id`, `reason`, `details`

#### Scopes

`email`, `groups`, `mcp:use`, `openid`, `profile`, `ssf.manage`, `ssf.read`

## lanyard/keyring

### Classes

```php
namespace Lanyard\Keyring;

class Detours extends \Keyring\Login\Detours
{
}

final class KeyringServiceProvider extends \Spatie\LaravelPackageTools\PackageServiceProvider
{
    public function configurePackage(\Spatie\LaravelPackageTools\Package $package): void;
    public function packageBooted(): void;
    public function packageRegistered(): void;
}
```

```php
namespace Lanyard\Keyring\Listeners;

final readonly class RecordInSecurityLog
{
    public const array TYPES = ['lanyard.token_issued', 'lanyard.refresh_token_reused', 'lanyard.signal_received', 'lanyard.logout_delivered', 'lanyard.logout_failed', 'lanyard.directory.lookup', 'lanyard.directory.invite', 'lanyard.access.member_added', 'lanyard.access.member_removed', 'lanyard.access.member_expiry_set', 'lanyard.access.assigned', 'lanyard.access.unassigned', 'lanyard.access.assignment_expiry_set', 'lanyard.access.requested', 'lanyard.access.request_approved', 'lanyard.access.request_denied'];
    public function __construct(\Keyring\Activity\SecurityLog $log, \Lanyard\Contracts\People $people);
    public function accessChanged(\Lanyard\Access\Events\AccessChanged $event): void;
    public function directoryCalled(\Lanyard\Directory\Events\DirectoryCalled $event): void;
    public function logoutDelivered(\Lanyard\Events\LogoutDelivered $event): void;
    public function logoutFailed(\Lanyard\Events\LogoutFailed $event): void;
    public function refreshTokenReused(\Lanyard\Events\RefreshTokenReused $event): void;
    public function signalReceived(\Lanyard\Events\SignalReceived $event): void;
    public function subscribe(): array;
    public function tokenIssued(\Lanyard\Events\TokenIssued $event): void;
}
```

```php
namespace Lanyard\Keyring\Responses;

class StatusResponse extends \Keyring\Http\Responses\StatusResponse
{
    public function toResponse($request);
}
```

### Configuration: `config/lanyard-keyring.php`

| Key | Default | Environment variables |
|---|---|---|
| `lanyard-keyring.responses` | `true` |  |
| `lanyard-keyring.sweep` | `true` |  |

### Stored and sent values

#### Keyring security-log types

`lanyard.token_issued`, `lanyard.refresh_token_reused`, `lanyard.signal_received`, `lanyard.logout_delivered`, `lanyard.logout_failed`, `lanyard.directory.lookup`, `lanyard.directory.invite`, `lanyard.access.member_added`, `lanyard.access.member_removed`, `lanyard.access.member_expiry_set`, `lanyard.access.assigned`, `lanyard.access.unassigned`, `lanyard.access.assignment_expiry_set`, `lanyard.access.requested`, `lanyard.access.request_approved`, `lanyard.access.request_denied`

#### Discovery document

```json
{
    "issuer": "https://idp.example",
    "authorization_endpoint": "https://idp.example/oidc/authorize",
    "token_endpoint": "https://idp.example/oidc/token",
    "userinfo_endpoint": "https://idp.example/oidc/userinfo",
    "jwks_uri": "https://idp.example/oidc/jwks",
    "end_session_endpoint": "https://idp.example/oidc/logout",
    "revocation_endpoint": "https://idp.example/oidc/revoke",
    "revocation_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post",
        "none"
    ],
    "response_types_supported": [
        "code"
    ],
    "response_modes_supported": [
        "query"
    ],
    "grant_types_supported": [
        "authorization_code",
        "client_credentials",
        "refresh_token"
    ],
    "subject_types_supported": [
        "pairwise"
    ],
    "id_token_signing_alg_values_supported": [
        "RS256"
    ],
    "code_challenge_methods_supported": [
        "S256"
    ],
    "token_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post",
        "none"
    ],
    "acr_values_supported": [
        "aal1",
        "aal2",
        "aal3"
    ],
    "prompt_values_supported": [
        "none",
        "login",
        "consent"
    ],
    "scopes_supported": [
        "openid",
        "email",
        "profile",
        "groups",
        "mcp:use",
        "ssf.read",
        "ssf.manage"
    ],
    "claims_supported": [
        "iss",
        "sub",
        "aud",
        "exp",
        "iat",
        "auth_time",
        "nonce",
        "acr",
        "amr",
        "sid",
        "azp",
        "email",
        "email_verified",
        "name",
        "family_name",
        "given_name",
        "middle_name",
        "nickname",
        "preferred_username",
        "profile",
        "picture",
        "website",
        "gender",
        "birthdate",
        "zoneinfo",
        "locale",
        "updated_at",
        "groups"
    ],
    "claims_parameter_supported": true,
    "request_parameter_supported": false,
    "request_uri_parameter_supported": false,
    "backchannel_logout_supported": true,
    "backchannel_logout_session_supported": true,
    "authorization_response_iss_parameter_supported": true,
    "introspection_endpoint": "https://idp.example/oidc/introspect",
    "introspection_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post"
    ]
}
```

## lanyard/laravel

### Classes

```php
namespace Lanyard\Laravel\Assurance;

final readonly class Verification
{
    public readonly int $at;
    public readonly \Lanyard\Laravel\Proof $proof;
    public function __construct(\Lanyard\Laravel\Proof $proof, int $at);
    public static function categoriesIn(array $verifications): array;
    public static function fromArray(array $stored): \Lanyard\Laravel\Assurance\Verification;
    public function toArray(): array;
}
```

```php
namespace Lanyard\Laravel;

enum Category: string
{
    case Knowledge = 'knowledge';
    case Possession = 'possession';
    case Inherence = 'inherence';
}

final class LaravelServiceProvider extends \Spatie\LaravelPackageTools\PackageServiceProvider
{
    public function configurePackage(\Spatie\LaravelPackageTools\Package $package): void;
    public function packageBooted(): void;
    public function packageRegistered(): void;
}

final readonly class Proof
{
    public readonly bool $attested;
    public readonly array $categories;
    public readonly bool $deviceBound;
    public readonly string $method;
    public readonly bool $phishingResistant;
    public function __construct(string $method, array $categories, bool $phishingResistant = false, bool $deviceBound = false, bool $attested = false);
    public static function emailedCode(): \Lanyard\Laravel\Proof;
    public function has(\Lanyard\Laravel\Category $category): bool;
    public function isAttestedKey(): bool;
    public function isFactor(): bool;
    public static function oneTimeCode(): \Lanyard\Laravel\Proof;
    public static function passkey(bool $deviceBound, bool $attested = false, bool $userVerified = true): \Lanyard\Laravel\Proof;
    public static function password(): \Lanyard\Laravel\Proof;
}

final readonly class Proofs
{
    public function passwordChecked(\Illuminate\Contracts\Auth\Authenticatable $user): void;
    public function record(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Laravel\Proof $proof): void;
    public function recordInsteadOfPassword(\Illuminate\Contracts\Auth\Authenticatable $user, \Lanyard\Laravel\Proof $proof): void;
}
```

```php
namespace Lanyard\Laravel\Hooks;

final readonly class PasskeyVerified
{
    public const string DELETED = 'Laravel\\Passkeys\\Events\\PasskeyDeleted';
    public const string EVENT = 'Laravel\\Passkeys\\Events\\PasskeyVerified';
    public const string REGISTERED = 'Laravel\\Passkeys\\Events\\PasskeyRegistered';
    public function deleted(\Laravel\Passkeys\Events\PasskeyDeleted $event): void;
    public function handle(\Laravel\Passkeys\Events\PasskeyVerified $event): void;
    public function registered(\Laravel\Passkeys\Events\PasskeyRegistered $event): void;
}
```

```php
namespace Lanyard\Laravel\Http\Middleware;

final readonly class TrackHostSession
{
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}
```

### Configuration: `config/lanyard-laravel.php`

| Key | Default | Environment variables |
|---|---|---|
| `lanyard-laravel.middleware_group` | `'web'` |  |
| `lanyard-laravel.levels.aal1` | `'password.confirm'` |  |
| `lanyard-laravel.hooks.fortify` | `true` |  |
| `lanyard-laravel.hooks.passkeys` | `true` |  |
| `lanyard-laravel.run_migrations` | `true` |  |

### Tables

#### `lanyard_host_sessions`

| Column | Type | Null | Default |
|---|---|---|---|
| `handle_hash` | `varchar` | no |  |
| `user_id` | `varchar` | no |  |
| `signed_in_at` | `integer` | no |  |
| `password_verified_at` | `integer` | yes |  |
| `proofs` | `text` | yes |  |
| `last_seen_at` | `integer` | no |  |
| `ended_at` | `integer` | yes |  |

- Primary key: `handle_hash`
- Index `lanyard_host_sessions_user_id_index`: `user_id`

### Stored and sent values

#### Discovery document

```json
{
    "issuer": "https://idp.example",
    "authorization_endpoint": "https://idp.example/oidc/authorize",
    "token_endpoint": "https://idp.example/oidc/token",
    "userinfo_endpoint": "https://idp.example/oidc/userinfo",
    "jwks_uri": "https://idp.example/oidc/jwks",
    "end_session_endpoint": "https://idp.example/oidc/logout",
    "revocation_endpoint": "https://idp.example/oidc/revoke",
    "revocation_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post",
        "none"
    ],
    "response_types_supported": [
        "code"
    ],
    "response_modes_supported": [
        "query"
    ],
    "grant_types_supported": [
        "authorization_code",
        "client_credentials",
        "refresh_token"
    ],
    "subject_types_supported": [
        "pairwise"
    ],
    "id_token_signing_alg_values_supported": [
        "RS256"
    ],
    "code_challenge_methods_supported": [
        "S256"
    ],
    "token_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post",
        "none"
    ],
    "acr_values_supported": [
        "aal1"
    ],
    "prompt_values_supported": [
        "none",
        "login",
        "consent"
    ],
    "scopes_supported": [
        "openid",
        "email",
        "profile",
        "groups",
        "mcp:use",
        "ssf.read",
        "ssf.manage"
    ],
    "claims_supported": [
        "iss",
        "sub",
        "aud",
        "exp",
        "iat",
        "auth_time",
        "nonce",
        "acr",
        "amr",
        "sid",
        "azp",
        "email",
        "email_verified",
        "name",
        "family_name",
        "given_name",
        "middle_name",
        "nickname",
        "preferred_username",
        "profile",
        "picture",
        "website",
        "gender",
        "birthdate",
        "zoneinfo",
        "locale",
        "updated_at",
        "groups"
    ],
    "claims_parameter_supported": true,
    "request_parameter_supported": false,
    "request_uri_parameter_supported": false,
    "backchannel_logout_supported": true,
    "backchannel_logout_session_supported": true,
    "authorization_response_iss_parameter_supported": true,
    "introspection_endpoint": "https://idp.example/oidc/introspect",
    "introspection_endpoint_auth_methods_supported": [
        "client_secret_basic",
        "client_secret_post"
    ]
}
```

## lanyard/directory

### Classes

```php
namespace Lanyard\Directory\Contracts;

interface Invitations
{
    public function holdsInvitation(\Illuminate\Http\Request|\Illuminate\Contracts\Session\Session $browser): bool;
    public function holdsInvitationFor(\Illuminate\Http\Request|\Illuminate\Contracts\Session\Session $browser, string $email): bool;
}
```

```php
namespace Lanyard\Directory;

final class DirectoryServiceProvider extends \Spatie\LaravelPackageTools\PackageServiceProvider
{
    public function configurePackage(\Spatie\LaravelPackageTools\Package $package): void;
    public function packageBooted(): void;
    public function packageRegistered(): void;
}

final readonly class Invitations implements \Lanyard\Directory\Contracts\Invitations
{
    public const int DAYS = 7;
    public function accept(\Illuminate\Http\Request $request): void;
    public function forget(\Illuminate\Contracts\Session\Session $session): void;
    public function holdsInvitation(\Illuminate\Http\Request|\Illuminate\Contracts\Session\Session $browser): bool;
    public function holdsInvitationFor(\Illuminate\Http\Request|\Illuminate\Contracts\Session\Session $browser, string $email): bool;
    public function link(string $email, string $to): string;
}
```

```php
namespace Lanyard\Directory\Events;

final readonly class DirectoryCalled
{
    public readonly string $action;
    public readonly string $clientId;
    public readonly string $clientName;
    public readonly array $meta;
    public readonly ?string $userId;
    public function __construct(string $clientId, string $clientName, string $action, array $meta, ?string $userId = null);
}
```

```php
namespace Lanyard\Directory\Jobs;

final class SendDirectoryInvite implements \Illuminate\Contracts\Queue\ShouldBeEncrypted, \Illuminate\Contracts\Queue\ShouldQueue
{
    public $afterCommit;
    public array $backoff;
    public $chainCatchCallbacks;
    public $chainConnection;
    public $chainQueue;
    public $chained;
    public readonly string $clientId;
    public $connection;
    public $debounceOwner;
    public $deduplicator;
    public $delay;
    public readonly string $email;
    public readonly string $inviteUrl;
    public $job;
    public $messageGroup;
    public $middleware;
    public $queue;
    public int $tries;
    public $uniqueLockOwner;
    public function __construct(string $clientId, string $email, string $inviteUrl);
    public function afterCommit();
    public function allOnConnection($connection);
    public function allOnQueue($queue);
    public function appendToChain($job);
    public function assertDeleted();
    public function assertDoesntHaveChain();
    public function assertFailed();
    public function assertFailedWith($exception);
    public function assertHasChain($expectedChain);
    public function assertNotDeleted();
    public function assertNotFailed();
    public function assertNotReleased();
    public function assertReleased($delay = null);
    public function attempts();
    public function beforeCommit();
    public function chain($chain);
    public function delay($delay);
    public function delete();
    public function dispatchNextJobInChain();
    public function fail($exception = null);
    public function handle(\Lanyard\Clients\Clients $clients, \Lanyard\Contracts\People $people, \Lanyard\Directory\Invitations $invitations, \Illuminate\Contracts\Notifications\Dispatcher $notifications): void;
    public function invokeChainCatchCallbacks($e);
    public function onConnection($connection);
    public function onGroup($group);
    public function onQueue($queue);
    public function prependToChain($job);
    public function release($delay = 0);
    public function releaseUsingBackoff();
    public function setJob(\Illuminate\Contracts\Queue\Job $job);
    public function through($middleware);
    public function withDeduplicator($deduplicator);
    public function withFakeQueueInteractions();
    public function withoutDelay();
}
```

```php
namespace Lanyard\Directory\Notifications;

final class DirectoryInvitation extends \Illuminate\Notifications\Notification
{
    public readonly string $clientName;
    public readonly bool $hasAccount;
    public readonly string $url;
    public function __construct(string $clientName, string $url, bool $hasAccount);
    public function toMail(object $notifiable): \Illuminate\Notifications\Messages\MailMessage;
    public function via(object $notifiable): array;
}
```

### Configuration: `config/lanyard-directory.php`

| Key | Default | Environment variables |
|---|---|---|
| `lanyard-directory.routes.api` | `null` |  |
| `lanyard-directory.routes.invitation` | `null` |  |
| `lanyard-directory.registration_route` | `'register'` |  |
| `lanyard-directory.max_batch` | `50` |  |
| `lanyard-directory.per_minute` | `60` |  |
| `lanyard-directory.invites_per_minute` | `10` |  |
| `lanyard-directory.invites_per_recipient_per_hour` | `5` |  |

### Routes

| Name | Method | Path | With |
|---|---|---|---|
| `lanyard.directory.users` | GET | `/oidc/directory/users` |  |
| `lanyard.directory.invites` | POST | `/oidc/directory/invites` |  |
| `lanyard.directory.invitation` | GET | `/oidc/invitations/continue` |  |

### Stored and sent values

#### Scopes it adds

`directory.invite`, `directory.read`

## lanyard/connect

### Classes

```php
namespace Lanyard\Connect;

class ConnectMisconfigured extends \LogicException
{
    public static function cannotPruneCookieSessions(): \Lanyard\Connect\ConnectMisconfigured;
    public static function directoryNeedsLanyard(string $name): \Lanyard\Connect\ConnectMisconfigured;
    public static function incompleteProvider(string $name): \Lanyard\Connect\ConnectMisconfigured;
    public static function insecureIssuer(string $name): \Lanyard\Connect\ConnectMisconfigured;
    public static function noAgentResource(): \Lanyard\Connect\ConnectMisconfigured;
    public static function noUserModel(): \Lanyard\Connect\ConnectMisconfigured;
    public static function subjectColumnWithSeveralProviders(): \Lanyard\Connect\ConnectMisconfigured;
    public static function unknownCredentialChangeRule(mixed $rule): \Lanyard\Connect\ConnectMisconfigured;
    public static function unknownProfile(string $name, mixed $profile): \Lanyard\Connect\ConnectMisconfigured;
    public static function unknownProvider(string $name): \Lanyard\Connect\ConnectMisconfigured;
}

class ConnectServiceProvider extends \Spatie\LaravelPackageTools\PackageServiceProvider
{
    public function configurePackage(\Spatie\LaravelPackageTools\Package $package): void;
    public function packageBooted(): void;
    public function packageRegistered(): void;
}

class Directory
{
    public function __construct(\Lanyard\Connect\OidcClient $oidc, \Illuminate\Contracts\Cache\Factory $caches, \Illuminate\Contracts\Encryption\Encrypter $encrypter, \Illuminate\Contracts\Config\Repository $config, \Psr\Clock\ClockInterface $clock);
    public function invite(string $email, string $inviteUrl): void;
    public function people(array $subs): array;
}

class InvalidSecurityEvent extends \RuntimeException
{
    public readonly string $err;
    public function __construct(string $err, string $description);
}

class InvalidToken extends \RuntimeException
{
}

class OidcClient
{
    public const int API_MAX_BYTES = 2097152;
    public const string BACKCHANNEL_LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';
    public const int FLOW_TTL = 600;
    public const int MAX_BYTES = 65536;
    public const int MAX_SECURITY_EVENT_AGE = 86400;
    public readonly \Lanyard\Connect\Provider $provider;
    public static function base64url(string $bytes): string;
    public function beginSignIn(string $redirectUri, array $parameters = [], ?string $intended = null, ?string $linkTo = null, ?string $domain = null): string;
    public function callApi(string $method, string $path, array $data = []): \Illuminate\Http\Client\Response;
    public static function claimedIssuer(string $jwt): string;
    public function clientId(): string;
    public function clientToken(): string;
    public function discovery(): array;
    public function endSessionEndpoint(): ?string;
    public function endpoint(string $name): string;
    public function finishSignIn(array $flow, string $code): array;
    public static function flows(\Illuminate\Contracts\Session\Session $session): array;
    public function forgetLogoutToken(string $jti): void;
    public function introspect(string $token): array;
    public function isFromTheIssuer(mixed $iss): bool;
    public function recordLogout(array $claims, string $jwt): bool;
    public function ssfConfiguration(): array;
    public function validateIdToken(string $jwt, string $nonce, ?int $maxAge = null, ?int $sentAt = null): array;
    public function validateLogoutToken(string $jwt): array;
    public function validateSecurityEvent(string $jwt): array;
}

final readonly class OidcClients
{
    public function beginSignIn(?string $provider = null, array $parameters = [], ?string $intended = null, ?string $linkTo = null, ?string $domain = null): string;
    public function callbackSegment(string $provider): ?string;
    public function callbackUrl(\Lanyard\Connect\OidcClient $oidc): string;
    public function for(?string $provider = null): \Lanyard\Connect\OidcClient;
    public function takeFlow(\Illuminate\Contracts\Session\Session $session, string $state): ?array;
}

enum Profile: string
{
    case Standard = 'standard';
    case Lanyard = 'lanyard';
    public function acrValues(): ?array;
    public function hasDirectory(): bool;
    public function requiresSid(): bool;
    public function requiresTypedLogoutTokens(): bool;
}

final readonly class Provider
{
    public readonly ?string $caBundle;
    public readonly int $cacheTtl;
    public readonly string $clientId;
    public readonly string $clientSecret;
    public readonly int $directoryCacheTtl;
    public readonly string $directoryPath;
    public readonly string $issuer;
    public readonly int $leeway;
    public readonly bool $linksByVerifiedEmail;
    public readonly int $maxTokenAge;
    public readonly string $name;
    public readonly \Lanyard\Connect\Profile $profile;
    public readonly array $scopes;
    public function __construct(string $name, \Lanyard\Connect\Profile $profile, string $issuer, string $clientId, string $clientSecret, array $scopes, ?string $caBundle, int $leeway, int $maxTokenAge, int $cacheTtl, bool $logoutTokenExp, ?array $acrMap, string $directoryPath, int $directoryCacheTtl, bool $linksByVerifiedEmail);
    public function acr(mixed $value): ?string;
    public function requiresLogoutTokenExp(): bool;
}

class ProviderUnavailable extends \RuntimeException
{
}

class ProviderUnreachable extends \Lanyard\Connect\ProviderUnavailable
{
}

final readonly class SsoDomains
{
    public function __construct(\Illuminate\Contracts\Config\Repository $config, \Illuminate\Contracts\Validation\Factory $validation);
    public function assertMayUsePassword(\Illuminate\Contracts\Auth\Authenticatable|string $user): void;
    public function assertProviderSignsIn(\Lanyard\Connect\Provider $provider, \Illuminate\Contracts\Auth\Authenticatable $user): void;
    public function assertProviderVouches(\Lanyard\Connect\Provider $provider, array $claims, ?string $domain): void;
    public static function domainOf(string $email): string;
    public function emailColumn(): string;
    public function providerFor(string $email): ?string;
    public function providerOf(\Illuminate\Contracts\Auth\Authenticatable $user): ?string;
}

final readonly class SsoSessions
{
    public const array CLAIMS = ['sub', 'email', 'email_verified', 'name', 'acr', 'amr', 'sid', 'auth_time'];
    public function canPrune(): bool;
    public function end(\Lanyard\Connect\Provider $provider, ?string $sub, ?string $sid, int $before): void;
    public function endSignedInBy(string $provider, string $sub): void;
    public function forget(\Illuminate\Contracts\Session\Session $session): void;
    public function forgetProviderSession(\Illuminate\Contracts\Session\Session $session): void;
    public function forgetStepUp(\Lanyard\Connect\Provider $provider, string $sub, ?string $sid, int $at): void;
    public function isLive(\Illuminate\Contracts\Session\Session $session): bool;
    public function pruneEnded(): int;
    public function remember(\Illuminate\Contracts\Session\Session $session, string $provider, array $claims): void;
    public function stepUpLapsedAt(\Illuminate\Contracts\Session\Session $session): ?int;
}
```

```php
namespace Lanyard\Connect\Http\Middleware;

class AuthenticateAgent
{
    public const string AGENT = 'lanyard.agent';
    public const string SCOPE = 'mcp:use';
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}

class EnsureSsoSessionIsLive
{
    public function __construct(\Lanyard\Connect\SsoSessions $sessions, \Illuminate\Contracts\Auth\Factory $auth);
    public function handle(\Illuminate\Http\Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response;
}

class RequireRecentVerification
{
    public function __construct(\Lanyard\Connect\OidcClients $clients, \Illuminate\Contracts\Config\Repository $config, \Psr\Clock\ClockInterface $clock, \Illuminate\Routing\Redirector $redirector, \Lanyard\Connect\SsoSessions $sessions);
    public function handle(\Illuminate\Http\Request $request, \Closure $next, ?string $maxAge = null): \Symfony\Component\HttpFoundation\Response;
}
```

### Configuration: `config/lanyard-connect.php`

| Key | Default | Environment variables |
|---|---|---|
| `lanyard-connect.default` | `'default'` |  |
| `lanyard-connect.providers.default.profile` | `'standard'` | `OIDC_PROFILE` |
| `lanyard-connect.providers.default.issuer` | `null` | `OIDC_ISSUER` |
| `lanyard-connect.providers.default.client_id` | `null` | `OIDC_CLIENT_ID` |
| `lanyard-connect.providers.default.client_secret` | `null` | `OIDC_CLIENT_SECRET` |
| `lanyard-connect.providers.default.scopes` | `['openid', 'email', 'profile']` |  |
| `lanyard-connect.providers.default.ca_bundle` | `null` | `OIDC_CA_BUNDLE` |
| `lanyard-connect.providers.default.leeway` | `30` |  |
| `lanyard-connect.providers.default.max_token_age` | `600` |  |
| `lanyard-connect.providers.default.cache_ttl` | `3600` |  |
| `lanyard-connect.providers.default.logout_token_exp` | `true` |  |
| `lanyard-connect.providers.default.acr` | `null` |  |
| `lanyard-connect.providers.default.directory.path` | `'/api/directory'` |  |
| `lanyard-connect.providers.default.directory.cache_ttl` | `300` |  |
| `lanyard-connect.providers.default.link_by_verified_email` | `false` |  |
| `lanyard-connect.domains` | `[]` | `OIDC_DOMAINS` |
| `lanyard-connect.home` | `'/'` |  |
| `lanyard-connect.max_age` | `300` |  |
| `lanyard-connect.routes.middleware` | `['web']` |  |
| `lanyard-connect.routes.sign_in` | `'login'` |  |
| `lanyard-connect.routes.initiate_login` | `'auth/initiate-login'` |  |
| `lanyard-connect.routes.callback` | `'auth/callback'` |  |
| `lanyard-connect.routes.sign_out` | `'logout'` |  |
| `lanyard-connect.routes.link` | `'auth/link'` |  |
| `lanyard-connect.routes.link_middleware` | `['password.confirm']` |  |
| `lanyard-connect.routes.email` | `'auth/email'` |  |
| `lanyard-connect.routes.backchannel_logout` | `'api/oidc/backchannel-logout'` |  |
| `lanyard-connect.routes.ssf_events` | `'api/ssf/events'` |  |
| `lanyard-connect.routes.names.sign_in` | `'login'` |  |
| `lanyard-connect.routes.names.sign_out` | `'logout'` |  |
| `lanyard-connect.signals.credential_change` | `'revoked'` |  |
| `lanyard-connect.live_sessions.enabled` | `true` |  |
| `lanyard-connect.live_sessions.groups` | `['web']` |  |
| `lanyard-connect.schedule` | `true` |  |
| `lanyard-connect.session_store` | `null` |  |
| `lanyard-connect.tables.sessions` | `'sso_sessions'` |  |
| `lanyard-connect.tables.identities` | `'sso_identities'` |  |
| `lanyard-connect.run_migrations` | `true` |  |
| `lanyard-connect.users.model` | `null` |  |
| `lanyard-connect.users.subject_column` | `null` |  |
| `lanyard-connect.users.email_column` | `'email'` |  |
| `lanyard-connect.agents.resource` | `null` | `OIDC_MCP_RESOURCE` |

### Routes

| Name | Method | Path | With |
|---|---|---|---|
| `login` | GET | `/login/{provider?}` |  |
| `oidc.email` | POST | `/auth/email` |  |
| `oidc.link` | POST | `/auth/link/{provider?}` |  |
| `oidc.unlink` | DELETE | `/auth/link/{provider?}` |  |
| `oidc.initiate-login` | GET | `/auth/initiate-login` |  |
| `oidc.callback` | GET | `/auth/callback/{provider?}` |  |
| `logout` | POST | `/logout` |  |
|  | POST | `/auth/initiate-login` |  |
| `oidc.backchannel-logout` | POST | `/api/oidc/backchannel-logout/{provider?}` |  |
| `oidc.ssf-events` | POST | `/api/ssf/events` |  |

### Commands

```text
lanyard-connect:prune
```

### Tables

#### `sso_identities`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `issuer` | `varchar` | no |  |
| `sub` | `varchar` | no |  |
| `user_id` | `varchar` | no |  |
| `created_at` | `datetime` | yes |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Unique index `sso_identities_issuer_sub_unique`: `issuer`, `sub`
- Unique index `sso_identities_issuer_user_id_unique`: `issuer`, `user_id`
- Index `sso_identities_user_id_index`: `user_id`

#### `sso_sessions`

| Column | Type | Null | Default |
|---|---|---|---|
| `id` | `integer` | no |  |
| `provider` | `varchar` | no | `'default'` |
| `sub` | `varchar` | yes |  |
| `sid` | `varchar` | yes |  |
| `session_id` | `varchar` | no |  |
| `step_up_lapsed_at` | `integer` | yes |  |
| `created_at` | `datetime` | no |  |
| `updated_at` | `datetime` | yes |  |

- Primary key: `id`
- Index `sso_sessions_provider_sid_index`: `provider`, `sid`
- Index `sso_sessions_provider_sub_index`: `provider`, `sub`
- Unique index `sso_sessions_session_id_unique`: `session_id`
