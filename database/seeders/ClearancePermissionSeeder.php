<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * Permissions for clearing people who leave.
 *
 *   clearance-view    look up what a person still has, see and print clearances
 *   clearance-give    give a clearance to somebody who has nothing left
 *   clearance-manage  clear somebody with things still open, and undo a clearance
 *
 * Amounts of school fees and staff advances need the rights of those pages as
 * well. Given to no role here; Super Admin gets every permission from
 * MissingPermissionsSeeder. Safe to re-run; permissions:sync picks it up by
 * its name after migrate.
 */
class ClearancePermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'clearance-view' => 'See clearances',
            'clearance-give' => 'Give clearance',
            'clearance-manage' => 'Clear with things open, undo',
        ] as $name => $title) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['group' => 'Clearance', 'title' => $title]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
