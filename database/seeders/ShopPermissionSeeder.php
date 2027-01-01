<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * Permissions for the school shop.
 *
 *   shop-sell    open a till, sell, take back within the days allowed, close the till
 *   shop-manage  items and prices, settings, late returns, see every sale
 *   shop-cash    receive the money of a closed till into the accounts
 *
 * None of them opens school fees. Given to no role here; Super Admin gets
 * every permission from MissingPermissionsSeeder. Safe to re-run;
 * permissions:sync picks it up by its name after migrate.
 */
class ShopPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'shop-sell' => 'Sell and take money',
            'shop-manage' => 'Manage the shop',
            'shop-cash' => 'Receive shop money',
        ] as $name => $title) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['group' => 'School shop', 'title' => $title]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
