<?php

namespace App\Support;

use App\User;
use Illuminate\Support\Facades\Auth;

/**
 * Only a Super Admin touches a Super Admin's account.
 *
 * The staff list hid the buttons, but the actions behind them never asked: with
 * the right to edit staff or change passwords, anyone could post a new password
 * or a new e-mail for a Super Admin and sign in as them.
 *
 * An Admin's role is nearly as wide and only a Super Admin may hand it out, so
 * what lets somebody in as an Admin (password, e-mail, switching on and off,
 * blocking, deleting) is for Admins and Super Admins. The rest of an Admin's
 * record, their phone or department, stays with whoever keeps staff records.
 */
class ProtectedAccount
{
    /** Is this a Super Admin's account? The program itself goes by is_admin, the roles screen by the role. */
    public static function isSuper(User $user): bool
    {
        return (int) $user->is_admin === 1 || $user->roles->contains('name', 'Super Admin');
    }

    /** May the signed-in person change nothing at all on this account? */
    public static function locked(User $target): bool
    {
        return self::isSuper($target) && self::by($target) !== null;
    }

    /** May the signed-in person not touch what this account signs in with? */
    public static function signInLocked(User $target): bool
    {
        $actor = self::by($target);

        return $actor !== null && (self::isSuper($target)
            || ($target->roles->contains('name', 'Admin') && !$actor->roles->contains('name', 'Admin')));
    }

    /** The signed-in person, when the rule applies to them: not a Super Admin, not their own account. */
    protected static function by(User $target): ?User
    {
        $actor = Auth::guard('web')->user();

        return $actor === null || (int) $actor->id === (int) $target->id || self::isSuper($actor) ? null : $actor;
    }

    public static function message(User $target): string
    {
        return self::isSuper($target)
            ? __('This is a Super Admin account, so only a Super Admin can change it. Nothing was saved.')
            : __('This is an Admin account, so only an Admin or a Super Admin can change how it signs in (e-mail, password, on or off). Nothing was saved.');
    }
}
