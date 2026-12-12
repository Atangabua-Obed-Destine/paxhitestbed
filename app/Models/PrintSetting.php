<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrintSetting extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'slug', 'title', 'header_left', 'header_center', 'header_right', 'body', 'footer_left', 'footer_center', 'footer_right', 'logo_left', 'logo_right', 'background', 'width', 'height', 'prefix', 'student_photo', 'barcode', 'status',
    ];

    /**
     * The payslip layout: the one saved on the Pay Slip Setting page, or the
     * default layout until that page has been saved. A school that never
     * opened that page used to get no print button and a "not found" page
     * for every payslip.
     */
    public static function payslip(): self
    {
        return static::where('slug', 'pay-slip')->first()
            ?? new static(['slug' => 'pay-slip', 'title' => 'Payslip', 'width' => '600px', 'height' => 'auto', 'status' => 1]);
    }
}
