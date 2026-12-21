<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A single-use invitation link. The token is only in the link (emailed by
 * the IdP); the table holds its SHA-256.
 *
 * @property int $id
 * @property int $team_id
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 */
class TeamInvite extends Model
{
    public const int VALID_DAYS = 7;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return array{0: self, 1: string} the invite and its token */
    public static function issue(Team $team): array
    {
        $token = Str::random(43);

        $invite = $team->invites()->create([
            'token_hash' => self::hash($token),
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        return [$invite, $token];
    }

    /** An open invite for this token: not used, not expired. */
    public static function findOpen(string $token): ?self
    {
        return self::query()->where('token_hash', self::hash($token))->open()->first();
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    /**
     * Use the invite for this user. Single use, even with two acceptances
     * at the same moment: only one update matches.
     */
    public function acceptFor(User $user): bool
    {
        $accepted = self::query()->whereKey($this->id)->open()
            ->update(['accepted_at' => now(), 'accepted_by' => $user->id]) === 1;

        if ($accepted) {
            $this->team->members()->syncWithoutDetaching([$user->id]);
        }

        return $accepted;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
