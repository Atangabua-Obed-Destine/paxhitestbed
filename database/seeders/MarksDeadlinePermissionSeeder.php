<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * marks-deadline-manage: set by when lecturers submit their marks, see who has,
 * give extra time, send reminders, and enter marks once a deadline has passed.
 *
 * Given to the academic office by role name, once, when it is first created. It
 * mirrors no older permission on purpose: those that come near (session-edit,
 * exam-publishing-submit) leave out the Registry or reach people who should not
 * get past a deadline. Taken from a role later, it stays taken.
 *
 * Safe to re-run; permissions:sync picks it up by its name after migrate.
 */
class MarksDeadlinePermissionSeeder extends Seeder
{
    public const ROLES = ['Super Admin', 'Academic Affairs', 'Registery', 'Registry', 'IT Administrator', 'VC'];

    public function run(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'marks-deadline-manage', 'guard_name' => 'web'],
            ['group' => 'Marks deadlines', 'title' => 'Manage marks deadlines']
        );

        if ($permission->wasRecentlyCreated) {
            foreach (Role::whereIn('name', self::ROLES)->where('guard_name', 'web')->get() as $role) {
                $role->givePermissionTo($permission);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
