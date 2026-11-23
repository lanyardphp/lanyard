<?php

namespace Lanyard\Agents;

use DateTimeImmutable;

/** A client acting for a person, as their agents page lists it (YourAgents::of()). */
final readonly class YourAgent
{
    /**
     * @param  string|null  $host  the host of a metadata-document client's ID (its URL), which is how people can tell who runs it
     * @param  list<string>  $apps  the apps whose resources it was allowed or holds a live token for, by name (a resource's URI when no client owns it now)
     * @param  list<string>  $scopes  the scopes it was allowed or holds a live token for
     * @param  DateTimeImmutable|null  $consentedAt  when the person first allowed it; null when they never had to
     * @param  DateTimeImmutable|null  $lastUsedAt  when it last got a token for them, while that token is kept (lanyard:purge)
     */
    public function __construct(
        public string $clientId,
        public string $name,
        public ?string $host,
        public array $apps,
        public array $scopes,
        public ?DateTimeImmutable $consentedAt,
        public ?DateTimeImmutable $lastUsedAt,
    ) {}
}
