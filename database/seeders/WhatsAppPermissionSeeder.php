<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * The automatic WhatsApp messages. Given to nobody but Super Admin (which gets
 * every permission from MissingPermissionsSeeder): who may write to every
 * student at once is for the school to say, on the roles screen.
 *
 * Safe to re-run; permissions:sync picks it up by its name after migrate.
 */
class WhatsAppPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'whatsapp-view' => 'See WhatsApp messages',
            'whatsapp-send' => 'Let WhatsApp lists go and answer replies',
            'whatsapp-setting' => 'Connect and set up WhatsApp',
        ] as $name => $title) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['group' => 'WhatsApp', 'title' => $title]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
