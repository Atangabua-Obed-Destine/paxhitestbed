<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The rows the database removes by itself together with a record (ON DELETE
 * CASCADE). They are read just before the delete, because afterwards nothing
 * says that they existed.
 */
class BelongingRows
{
    private const DEEP = 4;
    private const MOST = 500;

    private static ?array $children = null;

    /** @return array<int, array{table:string, row:array}> */
    public static function of(string $table, array $rows): array
    {
        $found = [];
        $seen = [];
        $level = [$table => $rows];

        for ($i = 0; $i < self::DEEP && $level; $i++) {
            $next = [];
            foreach ($level as $parent => $parents) {
                foreach (self::children()[$parent] ?? [] as [$child, $column, $key]) {
                    if (!Catalogue::watches($child)) {
                        continue;
                    }
                    $keys = array_values(array_unique(array_filter(array_column($parents, $key), fn ($v) => $v !== null)));
                    foreach (array_chunk($keys, 500) as $some) {
                        $left = self::MOST - count($found);
                        if ($left <= 0) {
                            return $found;
                        }
                        foreach (DB::table($child)->whereIn($column, $some)->limit($left)->get() as $row) {
                            $row = (array) $row;
                            $mark = $child . ':' . (isset($row['id']) ? $row['id'] : md5(serialize($row)));
                            if (isset($seen[$mark])) {
                                continue;
                            }
                            $seen[$mark] = true;
                            $found[] = ['table' => $child, 'row' => $row];
                            $next[$child][] = $row;
                        }
                    }
                }
            }
            $level = $next;
        }

        return $found;
    }

    /** parent table => [[child table, its column, the parent's column], ...] */
    private static function children(): array
    {
        // Slow to ask for, and only a deploy changes it (which empties the cache).
        return self::$children ??= Cache::remember('audit.cascades', 86400, function () {
            $children = [];
            $rows = DB::select(
                'select k.table_name as child, k.column_name as col, k.referenced_table_name as parent, k.referenced_column_name as pkey
                 from information_schema.key_column_usage k
                 join information_schema.referential_constraints r
                   on r.constraint_schema = k.constraint_schema and r.constraint_name = k.constraint_name and r.table_name = k.table_name
                 where k.constraint_schema = database() and r.delete_rule = ? and k.referenced_table_name is not null',
                ['CASCADE']
            );
            foreach ($rows as $r) {
                $r = array_change_key_case((array) $r);
                $children[$r['parent']][] = [$r['child'], $r['col'], $r['pkey']];
            }

            return $children;
        });
    }
}
