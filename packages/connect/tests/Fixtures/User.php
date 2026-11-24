<?php

namespace Lanyard\Connect\Tests\Fixtures;

use Illuminate\Auth\MustVerifyEmail as VerifiesEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A shadow user: nothing but an ID, and the subject when the users table
 * holds it (users.subject_column). Or a user of the app's own login, with
 * an email and a password.
 *
 * An app that verifies addresses (MustVerifyEmail): automatic linking
 * needs the user's own address verified.
 *
 * @property int $id
 * @property string|null $sub
 * @property string|null $email
 * @property string|null $password
 * @property string|null $email_verified_at
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use VerifiesEmail;

    protected $guarded = [];

    protected $rememberTokenName = '';
}
