<?php

namespace Lanyard\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A host's user model with more to map claims from, on the columns
 * MappedClaimsTest adds: a profile (an array cast), a note it hides, a
 * manager (a relation), accessors that give a scalar, a model and a
 * collection, and two it hides that give away the note, one of each kind.
 *
 * @property array<string, mixed>|null $profile
 */
class UserWithProfile extends User
{
    protected $hidden = ['password', 'remember_token', 'note', 'recovery_hint', 'vault_code'];

    protected function casts(): array
    {
        return [...parent::casts(), 'profile' => 'array'];
    }

    /** @return BelongsTo<self, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    /** @return Attribute<string, never> */
    protected function initials(): Attribute
    {
        return Attribute::get(fn (): string => implode('', array_map(fn (string $word) => mb_substr($word, 0, 1), explode(' ', (string) $this->getAttribute('name')))));
    }

    /** @return Attribute<Collection<int, self>, never> */
    protected function colleagues(): Attribute
    {
        return Attribute::get(fn () => self::query()->whereKeyNot($this->getKey())->get());
    }

    public function getBossAttribute(): ?self
    {
        return $this->manager;
    }

    public function getRecoveryHintAttribute(): string
    {
        return 'hint:'.$this->getAttribute('note');
    }

    /** @return Attribute<non-falsy-string, never> */
    protected function vaultCode(): Attribute
    {
        return Attribute::get(fn (): string => 'vault:'.$this->getAttribute('note'));
    }
}
