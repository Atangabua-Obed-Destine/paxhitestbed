<?php

namespace App\Support;

use App\User;
use Illuminate\Support\Facades\Auth;

/**
 * Nobody sets their own roles or their own pay, except a Super Admin.
 *
 * Whoever may edit staff records could otherwise hand themselves a role that
 * pays salaries, or raise their own salary. The staff form and the hourly rate
 * card both ask here, and so do roles: a role the person holds is their own
 * rights, so changing it is the same as changing their own roles.
 */
class OwnRecord
{
    /** Is this the signed-in person's own record, and are they not a Super Admin? */
    public static function locked($userId): bool
    {
        $actor = Auth::guard('web')->user();

        return $actor !== null && $userId && (int) $actor->id === (int) $userId && !$actor->hasRole('Super Admin');
    }

    /** Does the signed-in person hold this role, and are they not a Super Admin? */
    public static function holdsRole($roleId): bool
    {
        $actor = Auth::guard('web')->user();

        return $actor !== null && !$actor->hasRole('Super Admin') && $actor->roles->contains('id', (int) $roleId);
    }

    /** Would these posted values change the roles or the pay on the record? What was not posted changes nothing. */
    public static function changes(User $user, array $posted): bool
    {
        if (array_key_exists('roles', $posted)) {
            // roles the person holds but may not hand out are not on the form, so only an extra
            // one or a missing one they could have left in counts; missing ones are simply kept
            $extra = array_diff(array_map('intval', (array) $posted['roles']), $user->roles->pluck('id')->map(fn ($id) => (int) $id)->all());
            if ($extra) {
                return true;
            }
        }
        if (array_key_exists('basic_salary', $posted)
            && round((float) str_replace([',', ' '], '', (string) $posted['basic_salary']), 2) !== round((float) $user->basic_salary, 2)) {
            return true;
        }

        return array_key_exists('salary_type', $posted) && (int) $posted['salary_type'] !== (int) $user->salary_type;
    }

    public static function roleMessage(): string
    {
        return __('You have this role yourself, so only a Super Admin can change it.');
    }

    public static function message(): string
    {
        return __('Only a Super Admin can change your own roles or your own pay. Nothing was saved.');
    }
}
