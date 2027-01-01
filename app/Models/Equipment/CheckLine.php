<?php

namespace App\Models\Equipment;

use App\User;
use Illuminate\Database\Eloquent\Model;

class CheckLine extends Model
{
    public const SEEN = 'seen';
    /** Signed out or with the repairer: not in the room, and nobody has to look for it. */
    public const AWAY = 'away';
    public const MISSING = 'missing';
    /** Seen in this room, listed somewhere else. */
    public const EXTRA = 'extra';

    protected $table = 'equipment_check_lines';

    protected $fillable = ['equipment_check_id', 'equipment_item_id', 'listed', 'seen_at', 'seen_by', 'condition', 'result', 'where_now', 'action'];

    protected $casts = ['listed' => 'boolean', 'seen_at' => 'datetime'];

    public static function actionLabels(): array
    {
        return [
            'lost' => __('Marked as lost'),
            'looking' => __('Still being looked for'),
            'moved' => __('Moved to this room'),
            'left' => __('Goes back to its own room'),
            'changed' => __('Changed since the check, left as it is'),
        ];
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'equipment_item_id')->withTrashed();
    }

    public function check()
    {
        return $this->belongsTo(Check::class, 'equipment_check_id');
    }

    public function seer()
    {
        return $this->belongsTo(User::class, 'seen_by');
    }
}
