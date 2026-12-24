<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    /**
     * The first line of every delete action: a record that holds marks, money
     * or people is not deleted (App\Services\DeleteGuard). Returns the way back
     * with the reason, or null when the delete may go on.
     */
    protected function refuseDelete(\Illuminate\Database\Eloquent\Model $record): ?\Illuminate\Http\RedirectResponse
    {
        $refusal = app(\App\Services\DeleteGuard::class)->refusal($record);

        return $refusal === null ? null : redirect()->back()->with('refused', $refusal);
    }
}
