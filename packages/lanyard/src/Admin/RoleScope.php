<?php

namespace Lanyard\Admin;

use UnexpectedValueException;

/** What an admin role covers: everything, one group (by ID) or one client (by its client ID). */
final readonly class RoleScope
{
    public const string EVERYTHING = 'everything';

    public const string GROUP = 'group';

    public const string CLIENT = 'client';

    private function __construct(public string $type, public string $id) {}

    public static function everything(): self
    {
        return new self(self::EVERYTHING, '');
    }

    public static function group(int $id): self
    {
        return new self(self::GROUP, (string) $id);
    }

    public static function client(string $id): self
    {
        return new self(self::CLIENT, $id);
    }

    /**
     * @internal as a row of admin_roles holds it
     *
     * @throws UnexpectedValueException for a scope_type other than everything, group or client
     */
    public static function stored(string $type, string $id): self
    {
        return match ($type) {
            self::EVERYTHING => self::everything(),
            self::GROUP => self::group((int) $id),
            self::CLIENT => self::client($id),
            default => throw new UnexpectedValueException("An admin_roles row has the scope_type \"{$type}\"; it's everything, group or client. Correct or delete that row."),
        };
    }

    public function isEverything(): bool
    {
        return $this->type === self::EVERYTHING;
    }

    public function groupId(): ?int
    {
        return $this->type === self::GROUP ? (int) $this->id : null;
    }

    public function clientId(): ?string
    {
        return $this->type === self::CLIENT ? $this->id : null;
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }
}
