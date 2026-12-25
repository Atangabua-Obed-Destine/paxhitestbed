<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * The rights somebody removed from a role, so a deploy does not give them back.
 *
 * The permission seeders say "whoever holds X also gets Y", and permissions:sync
 * runs them after a migrate. A role that holds X and had Y taken away on the
 * roles screen looked exactly like a role that had never been given Y, so the
 * next deploy quietly returned it. That happened on 25 Dec 2026: a role had lost
 * the right to void a tax payment on the 17th and got it back with an unrelated
 * change.
 *
 * After each sync the grants are remembered. At the next one, a grant that was
 * there then and is not there now was taken away by a person, and stays away
 * until a person gives it back. A right that is new in the code was never held,
 * so it is still handed out as its seeder says. Kept by id, so a permission or
 * role deleted and created again counts as new.
 *
 * Super Admin is left out: it always holds everything.
 */
class RightsTakenAway
{
    private const TABLE = 'permission_sync_memory';

    /** @param array<int,string> $pairs "role_id:permission_id" */
    private function __construct(private bool $usable, private bool $known, private array $pairs)
    {
    }

    /** Compare what the roles hold now with what the last sync left. */
    public static function sinceLastSync(): self
    {
        if (!Schema::hasTable(self::TABLE)) {
            return new self(false, false, []);
        }

        $row = DB::table(self::TABLE)->orderByDesc('id')->first();
        if (!$row) {
            return new self(true, false, []);
        }

        $then = array_merge(json_decode($row->grants, true) ?: [], json_decode($row->taken_away, true) ?: []);
        $gone = array_diff(array_unique($then), self::grants());

        // A role or a permission that no longer exists has nothing to keep off.
        $roles = DB::table('roles')->get(['id', 'name', 'slug'])
            ->reject(fn ($r) => $r->slug === 'super-admin' || $r->name === 'Super Admin')->pluck('id')->flip();
        $permissions = DB::table('permissions')->pluck('id')->flip();

        return new self(true, true, array_values(array_filter($gone, function (string $pair) use ($roles, $permissions) {
            [$role, $permission] = explode(':', $pair);

            return isset($roles[$role], $permissions[$permission]);
        })));
    }

    /** Has a sync ever been remembered here? */
    public function known(): bool
    {
        return $this->known;
    }

    /**
     * Take off again whatever a seeder has just given back.
     *
     * @return array<int,string> "Role → permission"
     */
    public function takeOffAgain(): array
    {
        $back = $this->pairs ? array_intersect($this->pairs, self::grants()) : [];

        foreach ($back as $pair) {
            [$role, $permission] = explode(':', $pair);
            DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $permission)->delete();
        }

        if ($back) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return array_values(array_map(function (string $pair) {
            [$role, $permission] = explode(':', $pair);

            return DB::table('roles')->where('id', $role)->value('name') . ' → ' . DB::table('permissions')->where('id', $permission)->value('name');
        }, $back));
    }

    /** Remember what the roles hold now, and what is to be left off. */
    public function remember(): void
    {
        if (!$this->usable) {
            return;
        }

        $row = ['grants' => json_encode(self::grants()), 'taken_away' => json_encode($this->pairs), 'updated_at' => now()];
        $id = DB::table(self::TABLE)->max('id');

        $id ? DB::table(self::TABLE)->where('id', $id)->update($row)
            : DB::table(self::TABLE)->insert($row + ['created_at' => now()]);
    }

    /** @return array<int,string> */
    private static function grants(): array
    {
        return DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')
            ->get(['role_id', 'permission_id'])->map(fn ($g) => $g->role_id . ':' . $g->permission_id)->all();
    }
}
