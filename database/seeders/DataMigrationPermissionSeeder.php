<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Permissions for Admission > Data migration.
 *
 *   data-migration-view     see recorded years, uploads and download templates
 *   data-migration-import   set up recorded years, upload, import and withdraw
 *   data-migration-verify   verify mark sheets (phase 2; never the uploader)
 *   data-migration-activate switch migrated students' logins on and print
 *                           their password slips (phase 3)
 *   data-migration-reconcile record the school's figures, explain differences,
 *                           compare sample transcripts and sign off (phase 4)
 *
 * Each goes to whoever already imports students, so the registry that runs
 * admissions today runs the migration.
 *
 * Safe to re-run; permissions:sync picks it up by its name after migrate.
 */
class DataMigrationPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'data-migration-view', 'title' => 'See the data migration', 'mirrors' => ['student-import']],
            ['name' => 'data-migration-import', 'title' => 'Import data', 'mirrors' => ['student-import']],
            ['name' => 'data-migration-verify', 'title' => 'Verify migrated results', 'mirrors' => ['student-import']],
            ['name' => 'data-migration-activate', 'title' => "Activate migrated students' logins", 'mirrors' => ['student-import']],
            ['name' => 'data-migration-reconcile', 'title' => 'Reconcile the migration and sign it off', 'mirrors' => ['student-import']],
        ];

        foreach ($permissions as $permission) {
            $row = Permission::firstOrCreate(
                ['name' => $permission['name'], 'guard_name' => 'web'],
                ['name' => $permission['name'], 'guard_name' => 'web', 'group' => 'Data migration', 'title' => $permission['title']]
            );

            $sources = Permission::whereIn('name', $permission['mirrors'])->where('guard_name', 'web')->pluck('id');
            if ($sources->isEmpty()) {
                $this->command?->warn("{$permission['name']}: none of " . implode(', ', $permission['mirrors']) . ' exists; grant it by hand.');
                continue;
            }

            foreach (Role::whereHas('permissions', fn ($q) => $q->whereIn('id', $sources))->get() as $role) {
                if (!$role->hasPermissionTo($row)) {
                    $role->givePermissionTo($row);
                }
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
