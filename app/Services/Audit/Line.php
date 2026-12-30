<?php

namespace App\Services\Audit;

use Illuminate\Support\Collection;

/** A line of the audit trail as it stands in the table: for long lists, where a model for each would take minutes. */
#[\AllowDynamicProperties]
class Line
{
    public function __construct(object $row)
    {
        foreach ($row as $field => $value) {
            $this->$field = $value;
        }
        $this->id = (int) $this->id;
    }

    /** The Narrator reads models and these alike. */
    public function getRawOriginal(string $field)
    {
        return $this->$field ?? null;
    }

    /** @return Collection<int, self> */
    public static function get(\Illuminate\Contracts\Database\Query\Builder $query): Collection
    {
        return ($query instanceof \Illuminate\Database\Eloquent\Builder ? $query->toBase() : $query)->get()->map(fn ($row) => new self($row));
    }
}
