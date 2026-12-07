<?php

namespace App\Services\Migration;

use App\Mail\SendPassword;
use App\Models\Batch;
use App\Models\MailSetting;
use App\Models\MigrationActivation;
use App\Models\MigrationBatch;
use App\Models\Program;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Go-live: switching on the logins of migrated students, one group at a time.
 *
 * Imported students have no login (a random password nobody knows). Here a
 * group of them - by upload, then by status, programme and intake - gets a
 * temporary password, printed on a slip the school hands out. At first
 * sign-in each student must choose their own (must_change_password), so a
 * slip that goes astray is worthless once its owner has signed in.
 */
class LoginActivation
{
    /** No 0/O, 1/l/I: slips are read off paper. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public const STATUSES = ['1' => 'Current students', '2' => 'Graduates', '0' => 'Students who left'];

    /** Students of this upload still without a login, narrowed by the filters. */
    public function candidates(MigrationBatch $batch, array $filters): Collection
    {
        return $this->query($batch, $filters)->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** The choices the activation form offers for this upload. */
    public function options(MigrationBatch $batch): array
    {
        $students = $batch->students()->get(['id', 'program_id', 'batch_id', 'status', 'login', 'activation_id']);

        return [
            'programs' => Program::whereIn('id', $students->pluck('program_id')->unique())->orderBy('title')->pluck('title', 'id'),
            'intakes' => Batch::whereIn('id', $students->pluck('batch_id')->unique())->orderBy('title')->pluck('title', 'id'),
            'waiting' => $students->where('login', 0)->whereNull('activation_id')->count(),
            'total' => $students->count(),
        ];
    }

    /**
     * Switch the group's logins on. Returns the activation; the temporary
     * passwords are kept (encrypted, as for any student) for the slips.
     */
    public function activate(MigrationBatch $batch, array $filters, ?int $userId, bool $email = false): MigrationActivation
    {
        return DB::transaction(function () use ($batch, $filters, $userId, $email) {
            $students = $this->query($batch, $filters)->lockForUpdate()->get();
            if ($students->isEmpty()) {
                throw new \RuntimeException(__('Nobody in this group is waiting for a login.'));
            }

            $activation = MigrationActivation::create([
                'migration_batch_id' => $batch->id,
                'filters' => $this->clean($filters),
                'students' => $students->count(),
                'created_by' => $userId,
                'history' => [],
            ]);

            $now = now();
            $passwords = [];
            foreach ($students as $student) {
                $passwords[$student->id] = $this->give($student, $activation->id, $now);
            }

            if ($email) {
                $activation->emailed = $this->email($students, $passwords);
                $activation->save();
            }

            return $activation;
        });
    }

    /**
     * A lost slip, or a forgotten password with no email to reset it: a new
     * temporary password for one student of the activation.
     */
    public function reissue(MigrationActivation $activation, Student $student, ?int $userId): string
    {
        if ((int) $student->activation_id !== (int) $activation->id) {
            throw new \RuntimeException(__('This student was not activated in this group.'));
        }

        return DB::transaction(function () use ($activation, $student, $userId) {
            $password = $this->give($student, $activation->id, $student->activated_at ?: now());

            $history = $activation->history ?? [];
            $history[] = ['what' => 'reissued', 'student_id' => $student->id, 'by' => $userId, 'at' => now()->format('Y-m-d H:i')];
            $activation->history = $history;
            $activation->save();

            return $password;
        });
    }

    /** The slip's password, while the student has not chosen their own yet. */
    public static function slipPassword(Student $student): ?string
    {
        if (!$student->must_change_password || empty($student->password_text)) {
            return null;
        }

        try {
            return Crypt::decryptString($student->password_text);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** "Current students · HND - NURSING · intake 2024" */
    public static function describe(array $filters): string
    {
        $parts = [];
        $statuses = array_values(array_intersect_key(self::STATUSES, array_flip((array) ($filters['status'] ?? []))));
        $parts[] = $statuses ? implode(' + ', array_map('__', $statuses)) : __('Everyone in the upload');
        if (!empty($filters['program_id'])) {
            $parts[] = optional(Program::find($filters['program_id']))->title;
        }
        if (!empty($filters['intake_id'])) {
            $parts[] = __('intake :t', ['t' => optional(Batch::find($filters['intake_id']))->title]);
        }

        return implode(' · ', array_filter($parts));
    }

    public function tempPassword(): string
    {
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    private function give(Student $student, int $activationId, $at): string
    {
        $password = $this->tempPassword();
        $student->password = Hash::make($password);
        $student->password_text = Crypt::encryptString($password);
        $student->must_change_password = true;
        $student->login = 1;
        $student->activation_id = $activationId;
        $student->activated_at = $at;
        $student->failed_login_attempts = 0;
        $student->save();

        return $password;
    }

    private function email(Collection $students, array $passwords): int
    {
        $mail = MailSetting::where('status', '1')->first();
        if (!isset($mail->sender_email, $mail->sender_name)) {
            return 0;
        }

        $sent = 0;
        foreach ($students as $student) {
            if (empty($student->email)) {
                continue;
            }
            try {
                Mail::to($student->email, trim($student->first_name . ' ' . $student->last_name))->send(new SendPassword([
                    'name' => trim($student->first_name . ' ' . $student->last_name),
                    'student_id' => $student->student_id,
                    'email' => $student->email,
                    'password' => $passwords[$student->id],
                    'subject' => __('msg_your_login_credentials'),
                    'from' => $mail->sender_email,
                    'sender' => $mail->sender_name,
                ]));
                $sent++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function query(MigrationBatch $batch, array $filters)
    {
        $filters = $this->clean($filters);

        return Student::where('migration_batch_id', $batch->id)
            ->where('login', 0)
            ->whereNull('activation_id')
            ->when($filters['status'], fn ($q) => $q->whereIn('status', $filters['status']))
            ->when($filters['program_id'], fn ($q) => $q->where('program_id', $filters['program_id']))
            ->when($filters['intake_id'], fn ($q) => $q->where('batch_id', $filters['intake_id']));
    }

    private function clean(array $filters): array
    {
        $status = array_values(array_intersect(array_map('strval', (array) ($filters['status'] ?? [])), array_keys(self::STATUSES)));

        return [
            'status' => $status,
            'program_id' => !empty($filters['program_id']) ? (int) $filters['program_id'] : null,
            'intake_id' => !empty($filters['intake_id']) ? (int) $filters['intake_id'] : null,
        ];
    }
}
