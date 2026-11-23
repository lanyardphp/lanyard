<?php

namespace Lanyard\Access\Models;

use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;

/**
 * A group a client's groups claim may name (ClaimGroups).
 *
 * @property int $id
 * @property string $client_id
 * @property int $group_id
 */
class ClientClaimGroup extends Model
{
    public $timestamps = false;

    public function getTable(): string
    {
        return Lanyard::table('client_claim_groups');
    }
}
