<?php

namespace App\Models\Shop;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** One count of what came back on one line. Undone when it was a mistake, never erased. */
class SheetBack extends Model
{
    protected $table = 'shop_sheet_backs';

    protected $fillable = ['once', 'sheet_id', 'sheet_line_id', 'back', 'damaged', 'free', 'reason', 'done_by', 'undone_at', 'undone_by'];

    protected $casts = ['back' => 'integer', 'damaged' => 'integer', 'free' => 'integer', 'undone_at' => 'datetime'];

    public function line()
    {
        return $this->belongsTo(SheetLine::class, 'sheet_line_id');
    }

    public function doer()
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function undoer()
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /** "8 as new, 1 damaged" */
    public function words(): string
    {
        return collect([[$this->back, __(':n as new', ['n' => $this->back])], [$this->damaged, __(':n damaged or lost', ['n' => $this->damaged])], [$this->free, __(':n given free', ['n' => $this->free])]])
            ->filter(fn ($w) => $w[0] > 0)->pluck(1)->implode(', ');
    }
}
