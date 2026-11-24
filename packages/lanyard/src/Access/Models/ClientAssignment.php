<?php

namespace Lanyard\Access\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lanyard\Lanyard;
use Lanyard\Models\Client;
use Lanyard\Support\UtcDateTime;

/**
 * A group or a person, never both, who may use a client that isn't open to
 * everyone, until expires_at when that's set.
 *
 * @property int $id
 * @property string $client_id
 * @property int|null $group_id
 * @property string|null $user_id
 * @property CarbonInterface|null $expires_at stored in UTC (UtcDateTime), read in the app's zone
 * @property CarbonInterface|null $ended_at when the sweep acted on the expiry, in UTC too
 * @property string|null $requested_by
 * @property string|null $approved_by
 * @property CarbonInterface|null $created_at
 * @property-read Client $client
 * @property-read Group|null $group
 */
class ClientAssignment extends Model
{
    public const UPDATED_AT = null;

    public function getTable(): string
    {
        return Lanyard::table('client_assignments');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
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
