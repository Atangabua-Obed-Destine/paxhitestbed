<?php

namespace App\Models;

use App\Support\WhatsAppNumber;
use App\User;
use Illuminate\Database\Eloquent\Model;

/**
 * What one person answered when asked whether the school may write to them on
 * WhatsApp. No row: never asked, or no answer, so no automatic message.
 */
class WhatsAppConsent extends Model
{
    protected $table = 'whatsapp_consents';

    public const STUDENT = 'student';
    public const APPLICANT = 'applicant';
    public const STAFF = 'staff';

    protected $fillable = ['person_type', 'person_id', 'agreed', 'parent_agreed', 'how', 'recorded_by', 'answered_at'];

    protected $casts = ['agreed' => 'boolean', 'parent_agreed' => 'boolean', 'answered_at' => 'datetime'];

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** [type, id] of a person. An applicant answers once for all their applications. */
    public static function key($person): array
    {
        return match (true) {
            $person instanceof Student => [self::STUDENT, (int) $person->id],
            $person instanceof Applicant => [self::APPLICANT, (int) $person->id],
            $person instanceof Application && $person->applicant_id => [self::APPLICANT, (int) $person->applicant_id],
            $person instanceof Application => ['application', (int) $person->id],
            $person instanceof User => [self::STAFF, (int) $person->id],
        };
    }

    public static function of($person): ?self
    {
        [$type, $id] = self::key($person);
        $own = static::where('person_type', $type)->where('person_id', $id)->first();

        // Admitted since: the question they answered as an applicant was about
        // their fees and results too. Only while the number is the same one.
        if (!$own && $person instanceof Student) {
            $application = Application::where('student_id', $person->id)->whereNotNull('applicant_id')->latest('id')->first();
            if ($application && WhatsAppNumber::all($application->phone) == WhatsAppNumber::all($person->phone)) {
                $own = static::of($application);
            }
        }

        return $own;
    }

    public static function agreed($person): bool
    {
        return (bool) optional(static::of($person))->agreed;
    }

    public static function answer($person, bool $agreed, string $how, ?int $by = null, ?bool $parent = null): self
    {
        [$type, $id] = self::key($person);
        $row = static::firstOrNew(['person_type' => $type, 'person_id' => $id]);
        $row->fill(['agreed' => $agreed, 'how' => $how, 'recorded_by' => $by, 'answered_at' => now(),
            'parent_agreed' => $agreed && ($parent ?? (bool) $row->parent_agreed)]);
        $row->save();

        return $row;
    }
}
