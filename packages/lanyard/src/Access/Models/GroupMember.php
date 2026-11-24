<?php

namespace Lanyard\Access\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lanyard\Lanyard;
use Lanyard\Support\UtcDateTime;

/**
 * A person in a group, until expires_at when that's set.
 *
 * @property int $id
 * @property int $group_id
 * @property string $user_id
 * @property CarbonInterface|null $expires_at stored in UTC (UtcDateTime), read in the app's zone
 * @property CarbonInterface|null $ended_at when the sweep acted on the expiry, in UTC too
 * @property string|null $added_by who added them; null for an operator or the host's code
 * @property CarbonInterface|null $created_at
 * @property-read Group $group
 */
class GroupMember extends Model
{
    public const UPDATED_AT = null;

    public function getTable(): string
    {
        return Lanyard::table('group_members');
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    protected function casts(): array
    {
        return ['expires_at' => UtcDateTime::class, 'ended_at' => UtcDateTime::class];
    }
}
