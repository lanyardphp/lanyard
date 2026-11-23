<?php

namespace Lanyard\Access\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;

/**
 * A flat group of people, which clients can be assigned to.
 *
 * @property int $id
 * @property string $name never changes, since the groups claim sends it
 * @property string $display_name what a rename changes
 * @property string|null $min_acr the least level its members sign in to any client at (Groups::setMinimumAcr())
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Group extends Model
{
    public function getTable(): string
    {
        return Lanyard::table('groups');
    }
}
