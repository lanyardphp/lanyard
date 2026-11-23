<?php

namespace Lanyard\Assurance;

use Lanyard\Contracts\Assurance;

/**
 * The host's acr values in order, weakest first: a session at one level
 * meets every level below it. Values the host doesn't know meet nothing.
 */
final readonly class AcrLevels
{
    /** @param  non-empty-list<non-empty-string>  $levels */
    private function __construct(private array $levels) {}

    public static function of(Assurance $assurance): self
    {
        return new self($assurance->levels());
    }

    /** @return non-empty-list<non-empty-string> */
    public function all(): array
    {
        return $this->levels;
    }

    public function weakest(): string
    {
        return $this->levels[0];
    }

    /**
     * The weakest of the values asked for that the host knows: acr_values
     * lists values any of which will do (OIDC Core 3.1.2.1).
     *
     * @param  list<mixed>  $asked
     */
    public function weakestOf(array $asked): ?string
    {
        return collect($this->levels)->first(fn (string $level) => in_array($level, $asked, true));
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string> the ones the host knows, weakest first
     */
    public function known(array $values): array
    {
        return array_values(array_filter($this->levels, fn (string $level) => in_array($level, $values, true)));
    }

    public function meets(string $level, string $required): bool
    {
        $rank = array_search($level, $this->levels, true);
        $requiredRank = array_search($required, $this->levels, true);

        return $rank !== false && $requiredRank !== false && $rank >= $requiredRank;
    }

    /**
     * The strongest of these values a session at $level meets: the acr to
     * answer an essential acr request with (OIDC Core 5.5.1.1).
     *
     * @param  list<string>  $values
     */
    public function strongestMetBy(string $level, array $values): ?string
    {
        return collect($this->known($values))->reverse()->first(fn (string $value) => $this->meets($level, $value));
    }
}
