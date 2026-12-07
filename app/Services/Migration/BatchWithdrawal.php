<?php

namespace App\Services\Migration;

use App\Models\Fee;
use App\Models\MigrationBatch;
use App\Models\StudentEnroll;
use App\Models\StudentRelative;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Taking an upload back as a whole.
 *
 * Allowed only while nothing has been built on it: no student of the batch has
 * a login, a payment, a result or an enrolment the batch did not make. Past
 * that point a mistake is corrected record by record, never by deleting.
 *
 * Fees are deleted through the model, so their ledger entries are reversed by
 * the fee observer exactly as for any cancelled fee.
 */
class BatchWithdrawal
{
    /** Why this batch cannot be withdrawn; empty when it can. */
    public function blockers(MigrationBatch $batch): array
    {
        if ($batch->isWithdrawn()) {
            return [__('This upload was already withdrawn.')];
        }
        if ($batch->status === MigrationBatch::STATUS_VERIFIED) {
            return [__('This upload is verified and locked. The Registrar reopens it first, with a reason.')];
        }
        // A mark sheet or graduations file: nothing is built on it until it is
        // verified, so it can go while it is not.
        if ($batch->type !== MigrationBatch::TYPE_STUDENTS) {
            return [];
        }

        $studentIds = $batch->students()->pluck('id');
        $blockers = [];

        $withLogin = $batch->students()->where('login', 1)->count();
        if ($withLogin > 0) {
            $blockers[] = trans_choice(':count student of this upload already has a login.|:count students of this upload already have a login.', $withLogin, ['count' => $withLogin]);
        }

        $enrolIds = StudentEnroll::whereIn('student_id', $studentIds)->pluck('id');
        $paid = Fee::whereIn('student_enroll_id', $enrolIds)->where('paid_amount', '>', 0)->count();
        if ($paid > 0) {
            $blockers[] = trans_choice(':count fee of these students has a payment on it.|:count fees of these students have payments on them.', $paid, ['count' => $paid]);
        }

        $foreign = StudentEnroll::whereIn('student_id', $studentIds)
            ->where(fn ($q) => $q->whereNull('migration_batch_id')->orWhere('migration_batch_id', '!=', $batch->id))
            ->count();
        if ($foreign > 0) {
            $blockers[] = trans_choice(':count enrolment of these students was made by something else.|:count enrolments of these students were made by something else.', $foreign, ['count' => $foreign]);
        }

        $marks = DB::table('subject_markings')->whereIn('student_enroll_id', $enrolIds)->count();
        if ($marks > 0) {
            $blockers[] = trans_choice(':count result is recorded for these students.|:count results are recorded for these students.', $marks, ['count' => $marks]);
        }

        return $blockers;
    }

    public function withdraw(MigrationBatch $batch, string $reason, ?int $userId): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why the upload is withdrawn.'));
        }
        $blockers = $this->blockers($batch);
        if ($blockers !== []) {
            throw new RuntimeException(implode(' ', $blockers));
        }

        DB::transaction(function () use ($batch, $reason, $userId) {
            if ($batch->type === MigrationBatch::TYPE_MARKS) {
                app(MarkSheetImporter::class)->removeResults($batch);
            } elseif ($batch->type === MigrationBatch::TYPE_GRADUATIONS) {
                \App\Models\StudentGraduation::where('migration_batch_id', $batch->id)->delete();
            } else {
                $this->removeStudents($batch);
            }

            $batch->status = MigrationBatch::STATUS_WITHDRAWN;
            $batch->withdrawn_by = $userId;
            $batch->withdrawn_at = now();
            $batch->withdraw_reason = $reason;
            $batch->save();
        });
    }

    private function removeStudents(MigrationBatch $batch): void
    {
            $students = $batch->students()->get();
            $enrolments = StudentEnroll::whereIn('student_id', $students->pluck('id'))->get();

            foreach (Fee::whereIn('student_enroll_id', $enrolments->pluck('id'))->get() as $fee) {
                $fee->delete();
            }
            foreach ($enrolments as $enrolment) {
                $enrolment->subjects()->detach();
                $enrolment->delete();
            }
            StudentRelative::whereIn('student_id', $students->pluck('id'))->delete();
            foreach ($students as $student) {
                $student->delete();
            }
    }
}
