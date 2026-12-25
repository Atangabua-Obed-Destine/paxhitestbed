<?php

namespace App\Services\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * Every write of the application passes here, whether a model saves itself or a
 * page updates two hundred rows in one statement. The write itself is the
 * framework's own; what is added is a look at the rows before it, and a line in
 * the audit trail after it.
 */
class WatchedBuilder extends Builder
{
    public function insert(array $values)
    {
        if (!$recorder = $this->recorder('insert')) {
            return parent::insert($values);
        }

        $model = $recorder->claimInsert($this->tableName(), $values);
        $done = parent::insert($values);
        if ($done && $values) {
            $model ? $recorder->modelCreated($model, null, $values) : $recorder->rowsAdded($this->tableName(), $values);
        }

        return $done;
    }

    public function insertGetId(array $values, $sequence = null)
    {
        if (!$recorder = $this->recorder('insert')) {
            return parent::insertGetId($values, $sequence);
        }

        $model = $recorder->claimInsert($this->tableName(), $values);
        $id = parent::insertGetId($values, $sequence);
        $model ? $recorder->modelCreated($model, $id, $values) : $recorder->rowsAdded($this->tableName(), $values, $id);

        return $id;
    }

    public function insertOrIgnore(array $values)
    {
        $added = parent::insertOrIgnore($values);
        if ($added && ($recorder = $this->recorder('insert'))) {
            $recorder->rowsAdded($this->tableName(), $values, null, $added);
        }

        return $added;
    }

    public function insertUsing(array $columns, $query)
    {
        $added = parent::insertUsing($columns, $query);
        if ($added && ($recorder = $this->recorder('insert'))) {
            $recorder->manyRows('created', $this->tableName(), (int) $added, [], []);
        }

        return $added;
    }

    public function update(array $values)
    {
        if (!$recorder = $this->recorder('update')) {
            return parent::update($values);
        }

        if ($model = $recorder->claim('update', $this->tableName(), $this->wheres)) {
            $changed = parent::update($values);
            $recorder->modelChanged($model, $values);

            return $changed;
        }

        $before = $recorder->before($this);
        $changed = parent::update($values);
        if ($changed) {
            $recorder->rowsChanged($this->tableName(), $values, $before, (int) $changed);
        }

        return $changed;
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $changed = parent::upsert($values, $uniqueBy, $update);
        if ($changed && ($recorder = $this->recorder('insert'))) {
            $recorder->rowsAdded($this->tableName(), $values, null, null, 'updated');
        }

        return $changed;
    }

    public function delete($id = null)
    {
        if (!$recorder = $this->recorder('delete')) {
            return parent::delete($id);
        }

        if (!is_null($id)) {
            $this->where($this->from . '.id', '=', $id);
        }

        $model = $recorder->claim('delete', $this->tableName(), $this->wheres);
        $before = $model ? null : $recorder->before($this);
        // MySQL removes the rows that belong to these by itself, and says nothing.
        $lost = $recorder->goingWith($this->tableName(), $model ? [$recorder->original($model)] : ($before ?? []));
        $deleted = parent::delete();

        if ($deleted) {
            $model ? $recorder->modelDeleted($model) : $recorder->rowsDeleted($this->tableName(), $before, (int) $deleted);
            $recorder->rowsLost($lost);
        }

        return $deleted;
    }

    public function truncate()
    {
        $recorder = $this->recorder('delete');
        $count = $recorder ? $this->newQuery()->from($this->from)->count() : 0;
        parent::truncate();
        if ($count) {
            $recorder->manyRows('deleted', $this->tableName(), $count, [], []);
        }
    }

    /** The table without its alias; null when it is a sub-query. */
    public function tableName(): ?string
    {
        $from = $this->from instanceof Expression ? null : (string) $this->from;
        if ($from === null || $from === '' || str_contains($from, '(')) {
            return null;
        }

        $name = trim(preg_split('/\s+(as\s+)?/i', trim($from))[0], '`');

        return str_contains($name, '.') ? substr($name, strrpos($name, '.') + 1) : $name;
    }

    /** The name its columns go by in this query. */
    public function tableAlias(): string
    {
        return trim(last(preg_split('/\s+(as\s+)?/i', trim((string) $this->from))), '`');
    }

    private function recorder(string $op): ?Recorder
    {
        $table = $this->tableName();
        if (!$table || !app()->bound(Recorder::class)) {
            return null;
        }
        $recorder = app(Recorder::class);

        return $recorder->watching($table, $op) ? $recorder : null;
    }
}
