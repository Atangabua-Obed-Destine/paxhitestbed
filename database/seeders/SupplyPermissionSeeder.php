<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * Permissions for supplies, the pages that replaced the old Inventory.
 *
 *   supply-view      see what is left and the history
 *   supply-request   ask for supplies, and follow one's own requests
 *   supply-store     keep the store: receive, give out, move, count, the list
 *   supply-approve   answer requests and counts, throw away
 *
 * Given to no role here (Super Admin gets every permission from
 * MissingPermissionsSeeder). The old Inventory rights are not copied: they had
 * been handed to roles like Cleaner and Security, on pages nobody used.
 *
 * Safe to re-run; permissions:sync picks it up by its name after migrate.
 */
class SupplyPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'supply-view' => 'See supplies',
            'supply-request' => 'Ask for supplies',
            'supply-store' => 'Keep the store',
            'supply-approve' => 'Approve requests and counts',
        ] as $name => $title) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['group' => 'Supplies', 'title' => $title]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
