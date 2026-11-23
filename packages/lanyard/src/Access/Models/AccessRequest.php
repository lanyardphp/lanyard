<?php

namespace Lanyard\Access\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lanyard\Access\RequestState;
use Lanyard\Lanyard;
use Lanyard\Models\Client;

/**
 * A person asking to use a client.
 *
 * @property int $id
 * @property string $user_id
 * @property string $client_id
 * @property string|null $reason
 * @property RequestState $state
 * @property string|null $decided_by
 * @property CarbonInterface|null $decided_at
 * @property string|null $decision_reason
 * @property CarbonInterface|null $access_expires_at the expiry the approval gave the access
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Client $client
 */
class AccessRequest extends Model
{
    public function getTable(): string
    {
        return Lanyard::table('access_requests');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('state', RequestState::Pending);
    }

    protected function casts(): array
    {
        return ['state' => RequestState::class, 'decided_at' => 'datetime', 'access_expires_at' => 'datetime'];
    }
}
