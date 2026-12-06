<?php

namespace App\Services\Academic;

use App\Models\Grade;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentTransfer;
use App\Models\TransferCredit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The registry's credit evaluation for one transfer student: every course of
 * our programme before the semester they entered, each credited (with the old
 * school's course and mark) or owed. See TransferCredits for what a credit does.
 *
 * check() validates and summarises without writing, so the screen can show a
 * preview before anything is saved; save() writes exactly what check() returned.
 */
class TransferCreditEvaluation
{
    public const SCALES = [20, 100];

    public function __construct(protected TransferCredits $credits) {}

    /** The enrolment the student entered on: their first regular (non-resit) one. */
    public function entryEnrolment(Student $student): ?StudentEnroll
    {
        return StudentEnroll::where('student_id', $student->id)
            ->whereNotNull('semester_id')
            ->whereNotNull('program_id')
            ->with(['semester', 'program', 'session'])
            ->orderBy('id')
            ->get()
            ->filter(fn ($e) => $e->semester && !$e->semester->is_resit)
            ->first();
    }

    /**
     * @return array{student: Student, enrolment: ?StudentEnroll, groups: Collection, existing: Collection}
     */
    public function context(StudentTransfer $transfer): array
    {
        $student = $transfer->student;
        $enrolment = $student ? $this->entryEnrolment($student) : null;

        $groups = $enrolment
            ? $this->credits->coursesBefore((int) $enrolment->program_id, $enrolment->semester)
            : collect();

        $existing = $enrolment
            ? TransferCredit::where('student_id', $student->id)
                ->where('program_id', $enrolment->program_id)
                ->get()->keyBy('subject_id')
            : collect();

        return compact('student', 'enrolment', 'groups', 'existing');
    }

    /**
     * Validate the submitted rows (credits[subject_id][...]) against the
     * programme's courses.
     *
     * @return array{errors: list<string>, rows: list<array>, summary: array}
     */
    public function check(array $context, array $input): array
    {
        $errors = [];
        $rows = [];
        $grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $sum = ['credited' => 0, 'credited_credits' => 0.0, 'owed' => 0, 'owed_credits' => 0.0, 'points' => 0.0];

        foreach ($context['groups'] as $group) {
            foreach ($group['subjects'] as $subject) {
                $in = (array) ($input[$subject->id] ?? []);
                $decision = ($in['decision'] ?? TransferCredit::OWED) === TransferCredit::CREDITED
                    ? TransferCredit::CREDITED : TransferCredit::OWED;
                $credit = (float) $subject->credit_hour;
                $label = trim($subject->code . ' ' . $subject->title);

                $row = [
                    'subject' => $subject,
                    'subject_id' => (int) $subject->id,
                    'semester_id' => (int) $group['semester']->id,
                    'decision' => $decision,
                    'source_code' => trim((string) ($in['source_code'] ?? '')) ?: null,
                    'source_title' => trim((string) ($in['source_title'] ?? '')) ?: null,
                    'source_mark' => null,
                    'source_scale' => null,
                    'marks' => null,
                    'grade' => null,
                    'note' => trim((string) ($in['note'] ?? '')) ?: null,
                ];

                if ($decision === TransferCredit::CREDITED) {
                    $rawMark = str_replace(',', '.', trim((string) ($in['source_mark'] ?? '')));
                    $scale = (int) ($in['source_scale'] ?? 0);

                    if ($rawMark === '' || !is_numeric($rawMark)) {
                        $errors[] = __(':course: enter the mark from the previous school, or mark it as owed.', ['course' => $label]);
                    } elseif (!in_array($scale, self::SCALES, true)) {
                        $errors[] = __(':course: choose whether the mark is out of 20 or out of 100.', ['course' => $label]);
                    } elseif ((float) $rawMark < 0 || (float) $rawMark > $scale) {
                        $errors[] = __(':course: :mark is not a mark out of :scale.', ['course' => $label, 'mark' => $rawMark, 'scale' => $scale]);
                    } else {
                        $marks = TransferCredits::toHundred((float) $rawMark, $scale);
                        $pass = $this->credits->passMark($subject);

                        if (round($marks) < $pass) {
                            $errors[] = __(':course: :mark/:scale is :marks/100, below the pass mark of :pass. A course failed at the previous school cannot be credited; mark it as owed.', [
                                'course' => $label, 'mark' => $rawMark, 'scale' => $scale, 'marks' => $marks, 'pass' => $pass,
                            ]);
                        } else {
                            $grade = $grades->first(fn ($g) => round($marks) >= $g->min_mark && round($marks) <= $g->max_mark);
                            $row['source_mark'] = (float) $rawMark;
                            $row['source_scale'] = $scale;
                            $row['marks'] = $marks;
                            $row['grade'] = $grade;
                            $sum['credited']++;
                            $sum['credited_credits'] += $credit;
                            $sum['points'] += ($grade->point ?? 0) * $credit;
                        }
                    }

                    if (!$row['source_title'] && !$row['source_code']) {
                        $errors[] = __(':course: enter the matching course from the previous school\'s transcript.', ['course' => $label]);
                    }
                } else {
                    $sum['owed']++;
                    $sum['owed_credits'] += $credit;
                }

                $rows[] = $row;
            }
        }

        $sum['gpa'] = $sum['credited_credits'] > 0 ? round($sum['points'] / $sum['credited_credits'], 2) : null;

        return ['errors' => $errors, 'rows' => $rows, 'summary' => $sum];
    }

    /**
     * Write the checked rows. Courses no longer on the programme's list are
     * left alone rather than deleted.
     */
    public function save(StudentTransfer $transfer, array $context, array $rows, ?int $userId): void
    {
        DB::transaction(function () use ($transfer, $context, $rows, $userId) {
            foreach ($rows as $row) {
                $credit = TransferCredit::firstOrNew([
                    'student_id' => $context['student']->id,
                    'program_id' => $context['enrolment']->program_id,
                    'subject_id' => $row['subject_id'],
                ]);

                if (!$credit->exists) {
                    $credit->created_by = $userId;
                }

                $credit->fill([
                    'student_transfer_id' => $transfer->id,
                    'semester_id' => $row['semester_id'],
                    'decision' => $row['decision'],
                    'source_code' => $row['source_code'],
                    'source_title' => $row['source_title'],
                    'source_mark' => $row['source_mark'],
                    'source_scale' => $row['source_scale'],
                    'marks' => $row['marks'],
                    'note' => $row['note'],
                    'updated_by' => $userId,
                ]);
                $credit->save();
            }

            if ((string) $context['student']->is_transfer !== '1') {
                $context['student']->forceFill(['is_transfer' => '1'])->save();
            }
        });

        TransferCredits::forget();
    }
}
