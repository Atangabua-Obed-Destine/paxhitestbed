<?php

namespace App\Services\Admission;

use App\Models\Application;
use App\Models\Student;
use App\Models\StudentEnroll;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A graduate who applies again, for another programme.
 *
 * The school's rule (2026-12-07): such a person stays ONE student - one record,
 * one login - with several programmes. Each programme has its own matricule:
 * the new one is issued on the new enrolment, and the old one stays on the
 * finished programme's enrolments, transcript and certificate, and is never
 * issued to anybody else.
 *
 * Before this, admission always created a new student. With the same e-mail
 * address that was refused ("The email has already been taken"); with another
 * address it made a second record for the same person, whose results then
 * started again from nothing.
 *
 * The student record itself always describes the CURRENT programme - its
 * programme, batch and matricule - as a programme change already leaves it
 * (ProgrammeChange). Everything about the finished programme hangs off its own
 * enrolments, which are not touched.
 */
class ReturningStudent
{
    /**
     * Existing students this application may belong to, strongest match first.
     *
     * An e-mail address is a match on its own (the portal login is the e-mail
     * address). A phone number only counts together with the date of birth.
     *
     * @return Collection<int, array{student: Student, reason: string}>
     */
    public function matches(Application $application): Collection
    {
        $found = collect();

        // Strongest: the old matricule the applicant gave, confirmed by their
        // surname or date of birth. On its own a number proves nothing - it is
        // printed on receipts and ID cards other people may hold.
        $claim = $this->claim($application);
        if ($claim && $claim['status'] === 'confirmed') {
            $found->put($claim['student']->id, ['student' => $claim['student'], 'reason' => 'matricule']);
        }

        $emails = collect([$application->email, optional($application->applicant)->email])
            ->filter()
            ->map(fn ($email) => mb_strtolower(trim($email)))
            ->unique()
            ->values();

        if ($emails->isNotEmpty()) {
            Student::whereIn(DB::raw('LOWER(email)'), $emails->all())->get()
                ->each(function (Student $student) use ($found) {
                    $found->put($student->id, ['student' => $student, 'reason' => 'email']);
                });
        }

        $digits = substr(preg_replace('/\D+/', '', (string) $application->phone), -9);
        if ($application->dob && strlen($digits) >= 8) {
            Student::whereDate('dob', $application->dob)
                ->where('phone', 'like', '%' . $digits)
                ->get()
                ->each(function (Student $student) use ($found) {
                    if (!$found->has($student->id)) {
                        $found->put($student->id, ['student' => $student, 'reason' => 'phone_dob']);
                    }
                });
        }

        // Same first name, surname and date of birth: for somebody who changed
        // e-mail and phone and no longer has their matricule.
        if ($application->dob && trim((string) $application->first_name) !== '' && trim((string) $application->last_name) !== '') {
            Student::whereDate('dob', $application->dob)
                ->whereRaw('LOWER(TRIM(first_name)) = ?', [mb_strtolower(trim($application->first_name))])
                ->whereRaw('LOWER(TRIM(last_name)) = ?', [mb_strtolower(trim($application->last_name))])
                ->get()
                ->each(function (Student $student) use ($found) {
                    if (!$found->has($student->id)) {
                        $found->put($student->id, ['student' => $student, 'reason' => 'name_dob']);
                    }
                });
        }

        return $found->values();
    }

    /**
     * What the applicant said about studying here before, checked against the
     * records. Null when they said they had not.
     *
     * status:
     *   - confirmed   the matricule is a student's, and that student's surname
     *                 (or the earlier name the applicant gave) or date of birth
     *                 agrees with the applicant
     *   - mismatch    the matricule is a student's, but neither agrees: staff
     *                 check the applicant's identity before anything else
     *   - not_found   no student has ever had that matricule
     *   - none_given  they studied here but did not give a matricule
     *
     * For staff only. The applicant is never told whether, or with whom, a
     * matricule matched: that would let anybody look up who a number belongs to.
     *
     * @return array{status: string, matricule: ?string, student: ?Student, agrees: array<int, string>}|null
     */
    public function claim(Application $application): ?array
    {
        if (!$application->studied_here_before) {
            return null;
        }

        $matricule = self::normaliseMatricule($application->former_matricule);
        if ($matricule === null) {
            return ['status' => 'none_given', 'matricule' => null, 'student' => null, 'agrees' => []];
        }

        $student = $this->studentByMatricule($matricule);
        if (!$student) {
            return ['status' => 'not_found', 'matricule' => $matricule, 'student' => null, 'agrees' => []];
        }

        $agrees = [];
        $surnames = collect([$application->last_name, $application->former_name])
            ->filter()
            ->flatMap(fn ($name) => preg_split('/\s+/', mb_strtolower(trim($name))))
            ->filter()
            ->all();
        if (in_array(mb_strtolower(trim((string) $student->last_name)), $surnames, true)) {
            $agrees[] = 'surname';
        }
        if ($application->dob && $student->dob
            && \Illuminate\Support\Carbon::parse($application->dob)->isSameDay(\Illuminate\Support\Carbon::parse($student->dob))) {
            $agrees[] = 'date_of_birth';
        }

        return [
            'status' => $agrees ? 'confirmed' : 'mismatch',
            'matricule' => $matricule,
            'student' => $student,
            'agrees' => $agrees,
        ];
    }

    /**
     * The student a matricule belongs to: their current one, one of their
     * enrolments' (an earlier programme), or one retired by a programme change.
     */
    public function studentByMatricule(string $matricule): ?Student
    {
        $student = Student::where('student_id', $matricule)->first();
        if ($student) {
            return $student;
        }

        $enrolment = StudentEnroll::where('matricule', $matricule)
            ->orWhere('previous_matricule', $matricule)
            ->orderByDesc('id')
            ->first();

        return $enrolment ? Student::find($enrolment->student_id) : null;
    }

    /** "pax25mbh071 ", "#PAX25MBH071" and "PAX 25 MBH 071" are the same number. */
    public static function normaliseMatricule(?string $value): ?string
    {
        $value = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $value));

        return $value === '' ? null : $value;
    }

    /** The strongest match, or null. */
    public function match(Application $application): ?array
    {
        return $this->matches($application)->first();
    }

    /** Is this student one of the matches for this application? */
    public function belongsTo(Application $application, Student $student): bool
    {
        return $this->matches($application)->contains(fn ($m) => (int) $m['student']->id === (int) $student->id);
    }

    /** Plain words for how the match was made. */
    public static function reasonLabel(string $reason): string
    {
        return [
            'matricule' => __('the old matricule the applicant gave, with a matching name or date of birth'),
            'email' => __('same e-mail address'),
            'phone_dob' => __('same phone number and date of birth'),
            'name_dob' => __('same name and date of birth'),
        ][$reason] ?? $reason;
    }

    /**
     * The programmes this person has been on, newest first: programme,
     * matricule and where they stand on it.
     *
     * @return Collection<int, array{program_id: int, program: ?string, matricule: ?string, state: string, state_label: string}>
     */
    public function history(Student $student): Collection
    {
        return StudentEnroll::with('program')
            ->where('student_id', $student->id)
            ->orderByDesc('id')
            ->get()
            ->groupBy('program_id')
            ->map(function (Collection $enrolments) {
                $latest = $enrolments->first();
                $state = $enrolments->contains(fn ($e) => (string) $e->status === '1')
                    ? 'studying'
                    : ((string) $latest->status === '2' ? 'completed' : 'left');

                return [
                    'program_id' => (int) $latest->program_id,
                    'program' => optional($latest->program)->title,
                    'matricule' => $latest->matricule,
                    'state' => $state,
                    'state_label' => [
                        'studying' => __('studying'),
                        'completed' => __('completed'),
                        'left' => __('left'),
                    ][$state],
                ];
            })
            ->values();
    }

    /**
     * Why this student cannot be admitted to this programme on their existing
     * record. Empty when they can.
     *
     * @return array<int, string>
     */
    public function blockers(Student $student, int $programId): array
    {
        $blockers = [];
        $history = $this->history($student);

        $same = $history->firstWhere('program_id', $programId);
        if ($same) {
            $blockers[] = __(':name has already been admitted to :programme (:matricule). A programme is taken once; there is no second admission to it.', [
                'name' => trim($student->first_name . ' ' . $student->last_name),
                'programme' => $same['program'],
                'matricule' => $same['matricule'],
            ]);
        }

        foreach ($history->where('state', 'studying') as $current) {
            if ((int) $current['program_id'] === $programId) {
                continue;
            }
            $blockers[] = __(':name is still studying :programme (:matricule). Graduate them first on Student > Course Graduation; to move them to another programme instead, use Programme Change.', [
                'name' => trim($student->first_name . ' ' . $student->last_name),
                'programme' => $current['program'],
                'matricule' => $current['matricule'],
            ]);
        }

        return $blockers;
    }

    /**
     * Put the new programme on the student's existing record.
     *
     * Writes, in the caller's transaction: a new enrolment carrying a new
     * matricule (the intake's year, the new programme's faculty and degree
     * code), and the student record moved onto that programme, batch and
     * matricule, active again. The finished programme's enrolments keep their
     * matricule and status.
     *
     * The matricule is claimed by writing it to students.student_id, which is
     * unique: if another admission took the same number in the meantime, the
     * write is refused and the next number is generated, as for a new student
     * (Student::saveWithIssuedId).
     */
    public function admit(Student $student, array $data, ?int $userId = null, int $attempts = 5): StudentEnroll
    {
        $refused = null;

        for ($attempt = 1; ; $attempt++) {
            $matricule = Student::generateEnrollmentMatricule($student->id, $data['program'], $data['batch'], $refused);

            $student->program_id = $data['program'];
            $student->batch_id = $data['batch'];
            $student->student_id = $matricule;
            $student->status = '1';
            if (!empty($data['admission_date'])) {
                $student->admission_date = $data['admission_date'];
            }
            $student->updated_by = $userId;

            try {
                $student->save();
                break;
            } catch (QueryException $e) {
                $isDuplicate = ($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'student_id');
                if (!$isDuplicate || $attempt >= $attempts) {
                    throw $e;
                }

                // Not on the list this transaction reads: start after it.
                $refused = $matricule;
            }
        }

        $enroll = new StudentEnroll();
        $enroll->student_id = $student->id;
        $enroll->program_id = $data['program'];
        $enroll->session_id = $data['session'];
        $enroll->semester_id = $data['semester'];
        $enroll->section_id = $data['section'];
        $enroll->matricule = $matricule;
        $enroll->status = '1';
        $enroll->created_by = $userId;
        $enroll->save();

        return $enroll;
    }
}
