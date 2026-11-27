<?php

namespace Lanyard\Subjects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lanyard\Admin\AdminRoles;
use Lanyard\People\UserProviderPeople;

/**
 * Forgets a user's subjects, grants and access, and revokes every admin
 * role they may take (each an audit row with no actor), once the user is
 * really gone: on delete, or on force delete for a model that soft deletes, so a
 * restored user is still the same person to every client, with the same
 * access. Nothing points at the users table, so nothing else would.
 * LanyardServiceProvider listens with it to the guard's user model, whose
 * event comes for that class on any connection or table: only a record of
 * the guard's provider is one of its people (UserProviderPeople::isOwnModel()).
 */
final readonly class ForgetDeletedUsers
{
    public function __construct(private Subjects $subjects, private UserProviderPeople $people, private AdminRoles $roles) {}

    /**
     * The Eloquent event that says a user of this model is really gone.
     *
     * @param  class-string<Model&Authenticatable>  $model
     */
    public static function eventFor(string $model): string
    {
        $gone = in_array(SoftDeletes::class, class_uses_recursive($model), true) ? 'forceDeleted' : 'deleted';

        return "eloquent.{$gone}: {$model}";
    }

    public function handle(Authenticatable $user): void
    {
        if (! $this->people->isOwnModel($user)) {
            return;
        }

        $this->subjects->forget((string) $user->getAuthIdentifier());
        $this->roles->revokeAll((string) $user->getAuthIdentifier(), null);
    }
}
