<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The activity bubble's settings: "Ask" per portal and its daily limits (one row). */
class ActivitySetting extends Model
{
    protected $fillable = ['ask_staff', 'ask_student', 'ask_applicant', 'limit_staff', 'limit_student', 'limit_applicant', 'updated_by'];

    protected $casts = ['ask_staff' => 'boolean', 'ask_student' => 'boolean', 'ask_applicant' => 'boolean'];

    public static function current(): self
    {
        return static::query()->first() ?? static::create([]);
    }

    public function askOn(string $portal): bool
    {
        return (bool) $this->{'ask_' . $portal};
    }

    public function limitFor(string $portal): int
    {
        return max(1, (int) $this->{'limit_' . $portal});
    }
}
