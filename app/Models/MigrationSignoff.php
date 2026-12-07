<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The Registrar's sign-off of the reconciliation, with the figures approved. */
class MigrationSignoff extends Model
{
    protected $fillable = ['signed_by', 'note', 'figures', 'fingerprint'];

    protected $casts = [
        'figures' => 'array',
    ];

    public function signer()
    {
        return $this->belongsTo(\App\User::class, 'signed_by');
    }
}
