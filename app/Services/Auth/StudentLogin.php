<?php

namespace App\Services\Auth;

use App\Models\Student;
use App\Models\StudentEnroll;

/**
 * Who is signing in to the student portal: an email address or a matricule.
 *
 * Many migrated students have no email, so the matricule printed on their
 * slip is their sign-in name. Any matricule the student has held works: the
 * current one (students.student_id) and those of earlier programmes, which a
 * graduate who came back for another programme may still remember.
 */
class StudentLogin
{
    /** The student this sign-in name belongs to, or null when none or ambiguous. */
    public function find(?string $login): ?Student
    {
        $login = trim((string) $login);
        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            $found = Student::whereRaw('LOWER(email) = ?', [mb_strtolower($login)])->limit(2)->get();

            return $found->count() === 1 ? $found->first() : null;
        }

        $matricule = self::normalise($login);

        $ids = Student::whereRaw("UPPER(REPLACE(student_id, ' ', '')) = ?", [$matricule])->pluck('id')
            ->merge(StudentEnroll::whereRaw("UPPER(REPLACE(matricule, ' ', '')) = ?", [$matricule])->pluck('student_id'))
            ->unique()
            ->values();

        return $ids->count() === 1 ? Student::find($ids->first()) : null;
    }

    /** "pax 25 mbh 071" and "PAX25MBH071" are the same matricule. */
    public static function normalise(string $matricule): string
    {
        return strtoupper(preg_replace('/\s+/', '', $matricule));
    }
}
