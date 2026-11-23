<?php

namespace Lanyard;

/**
 * The scopes clients may be registered for, with what each lets them do:
 * lanyard.scopes, plus any a module adds while the provider boots. Fixed
 * once booted.
 */
final class Scopes
{
    /** @param  array<string, string>  $scopes  name => what it lets a client do */
    public function __construct(private array $scopes) {}

    /** @param  array<string, string>  $scopes */
    public function add(array $scopes): void
    {
        $this->scopes = [...$this->scopes, ...$scopes];
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->scopes);
    }

    public function has(string $name): bool
    {
        return isset($this->scopes[$name]);
    }

    /** What the scope lets a client do, as people read it on the consent page; its name when it says nothing. */
    public function description(string $name): string
    {
        return $this->scopes[$name] ?? $name;
    }
}
