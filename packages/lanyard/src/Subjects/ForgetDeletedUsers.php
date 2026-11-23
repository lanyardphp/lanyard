<?php

namespace Lanyard\Subjects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Forgets a user's subjects, grants and access once the user is really
 * gone: on delete, or on force delete for a model that soft deletes, so a
 * restored user is still the same person to every client, with the same
 * access. Nothing points at the users table, so nothing else would.
 * LanyardServiceProvider listens with it to the guard's user model.
 */
final readonly class ForgetDeletedUsers
{
    public function __construct(private Subjects $subjects) {}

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
        $this->subjects->forget((string) $user->getAuthIdentifier());
    }
}
