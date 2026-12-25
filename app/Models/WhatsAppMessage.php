<?php

namespace App\Models;

use App\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A message to a student or applicant on WhatsApp.
 *
 * For now a member of staff sends it from their own WhatsApp: the system
 * opens it there with the words ready, and that is all it can know. So the
 * status is "opened", never "sent".
 */
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'kind', 'subject_id', 'student_id', 'application_id', 'number', 'body', 'status', 'created_by',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
