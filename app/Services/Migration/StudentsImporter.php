<?php

namespace App\Services\Migration;

use App\Models\Batch;
use App\Models\EnrollSubject;
use App\Models\MigrationBatch;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentRelative;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The Students file of the data migration: one row per student.
 *
 * check() reads the file and judges every row; it writes nothing. The school
 * sees that verdict as a preview. import() checks the file again - never
 * trusting a preview that may be stale - and only then writes.
 *
 * Each row ends up one of:
 *   - create : a new student
 *   - skip   : already here under that matricule, same person - so sending the
 *              same file twice creates nothing the second time
 *   - error  : blocks the whole file until it is corrected
 *
 * Written per student: the student (login switched off until activation,
 * App\Services\Migration\Activation in phase 3), a guardian if given, and for
 * a current student the enrolment in the semester they are in now, with that
 * semester's compulsory courses and this year's fees raised by the normal
 * rules (App\Services\AnnualFeeAssignment). Past semesters and results come
 * from the mark sheets (phase 2), on recorded years.
 */
class StudentsImporter
{
    /** Columns of the template, in order. Starred ones are required. */
    public const COLUMNS = [
        'matricule*', 'surname*', 'first_names*', 'sex*', 'date_of_birth*', 'nationality', 'phone', 'email',
        'national_id', 'programme*', 'intake_year*', 'status*', 'current_semester', 'left_year', 'left_reason',
        'guardian_name', 'guardian_phone', 'address',
    ];

    /** Headings people actually write, mapped to ours (after SheetReader::key). */
    public const ALIASES = [
        'student_id' => 'matricule', 'mat' => 'matricule', 'matricule_no' => 'matricule', 'numero_matricule' => 'matricule', 'reg_no' => 'matricule', 'registration_number' => 'matricule',
        'nom' => 'surname', 'last_name' => 'surname', 'family_name' => 'surname', 'name' => 'surname',
        'prenom' => 'first_names', 'prenoms' => 'first_names', 'first_name' => 'first_names', 'given_names' => 'first_names', 'given_name' => 'first_names', 'other_names' => 'first_names',
        'sexe' => 'sex', 'gender' => 'sex',
        'date_de_naissance' => 'date_of_birth', 'dob' => 'date_of_birth', 'birth_date' => 'date_of_birth', 'born_on' => 'date_of_birth', 'ne_le' => 'date_of_birth',
        'nationalite' => 'nationality',
        'telephone' => 'phone', 'tel' => 'phone', 'phone_number' => 'phone', 'mobile' => 'phone',
        'e_mail' => 'email', 'courriel' => 'email', 'email_address' => 'email',
        'cni' => 'national_id', 'national_id_card' => 'national_id', 'id_card' => 'national_id',
        'program' => 'programme', 'programme_code' => 'programme', 'program_code' => 'programme', 'filiere' => 'programme',
        'intake' => 'intake_year', 'year_of_entry' => 'intake_year', 'entry_year' => 'intake_year', 'annee_d_entree' => 'intake_year', 'batch' => 'intake_year', 'promotion' => 'intake_year',
        'statut' => 'status',
        'semestre_actuel' => 'current_semester', 'semester' => 'current_semester', 'level' => 'current_semester', 'niveau' => 'current_semester',
        'annee_de_depart' => 'left_year', 'year_left' => 'left_year', 'motif_de_depart' => 'left_reason', 'reason_left' => 'left_reason',
        'parent' => 'guardian_name', 'tuteur' => 'guardian_name', 'parent_name' => 'guardian_name', 'parent_phone' => 'guardian_phone', 'telephone_parent' => 'guardian_phone',
        'adresse' => 'address',
    ];

    private const REQUIRED = ['matricule', 'surname', 'first_names', 'sex', 'date_of_birth', 'programme', 'intake_year', 'status'];

    private ?Session $currentSession = null;

    /**
     * Read and judge a file. Writes nothing.
     *
     * @return array{rows: list<array>, counts: array<string,int>, problems: list<string>, can_import: bool}
     */
    public function check(string $path, string $originalName): array
    {
        [$headers, $rows] = SheetReader::read($path, $originalName, self::ALIASES);

        $missing = array_values(array_diff(self::REQUIRED, $headers));
        if ($missing !== []) {
            return ['rows' => [], 'counts' => [], 'problems' => [__('The file has no column for: :columns. Start from the template.', ['columns' => implode(', ', $missing)])], 'can_import' => false];
        }
        if ($rows === []) {
            return ['rows' => [], 'counts' => [], 'problems' => [__('The file has no students in it.')], 'can_import' => false];
        }

        $this->currentSession = Session::where('current', 1)->where('status', 1)->first();
        $problems = [];
        if (!$this->currentSession) {
            $problems[] = __('No academic year is set as current. Set the current year before importing current students.');
        }

        $judged = [];
        foreach ($rows as $index => $row) {
            $judged[] = $this->judge(SheetReader::combine($headers, $row), $index + 2);
        }

        $this->duplicatesWithinFile($judged);

        $counts = ['create' => 0, 'skip' => 0, 'error' => 0, 'active' => 0, 'graduated' => 0, 'left' => 0, 'warnings' => 0];
        foreach ($judged as $row) {
            $counts[$row['outcome']]++;
            if ($row['outcome'] === 'create') {
                $counts[$row['data']['status']]++;
            }
            $counts['warnings'] += count($row['warnings']);
        }

        $canImport = $counts['error'] === 0 && $counts['create'] > 0
            && ($counts['active'] === 0 || $this->currentSession !== null);

        return ['rows' => $judged, 'counts' => $counts, 'problems' => $problems, 'can_import' => $canImport];
    }

    /**
     * Check the file again and write it, as one batch, all or nothing.
     *
     * @throws \RuntimeException when the file no longer passes its checks
     */
    public function import(string $path, string $originalName, string $storedPath, ?int $userId): MigrationBatch
    {
        $report = $this->check($path, $originalName);
        if (!$report['can_import']) {
            throw new \RuntimeException(__('The file no longer passes its checks. Upload it again to see why.'));
        }

        return DB::transaction(function () use ($report, $originalName, $storedPath, $userId) {
            $batch = MigrationBatch::create([
                'type' => MigrationBatch::TYPE_STUDENTS,
                'status' => MigrationBatch::STATUS_IMPORTED,
                'file_name' => $originalName,
                'stored_path' => $storedPath,
                'created_by' => $userId,
            ]);

            $created = ['active' => 0, 'graduated' => 0, 'left' => 0, 'enrolments' => 0, 'fees' => 0, 'fee_total' => 0.0, 'batches_created' => []];

            foreach ($report['rows'] as $row) {
                if ($row['outcome'] !== 'create') {
                    continue;
                }
                $data = $row['data'];
                $intake = $this->intakeBatch($data['intake_year'], $data['program_id'], $created['batches_created']);

                $student = new Student();
                $student->student_id = $data['matricule'];
                $student->first_name = $data['first_names'];
                $student->last_name = $data['surname'];
                $student->gender = $data['gender'];
                $student->dob = $data['dob'];
                $student->email = $data['email'];
                $student->phone = $data['phone'];
                $student->nationality = $data['nationality'];
                $student->national_id = $data['national_id'];
                $student->present_address = $data['address'];
                $student->program_id = $data['program_id'];
                $student->batch_id = $intake->id;
                $student->admission_date = $intake->start_date ?: $data['intake_year'] . '-10-01';
                $student->status = ['active' => '1', 'graduated' => '2', 'left' => '0'][$data['status']];
                $student->left_year = $data['status'] === 'left' ? $data['left_year'] : null;
                $student->left_reason = $data['status'] === 'left' ? $data['left_reason'] : null;
                // No login until the school activates this group at go-live: a
                // random password nobody knows, and login switched off.
                $student->password = Hash::make(Str::random(40));
                $student->login = 0;
                $student->migration_batch_id = $batch->id;
                $student->created_by = $userId;
                $student->save();

                if ($data['guardian_name'] !== null || $data['guardian_phone'] !== null) {
                    $relative = new StudentRelative();
                    $relative->student_id = $student->id;
                    $relative->relation = __('Guardian');
                    $relative->name = $data['guardian_name'] ?? '';
                    $relative->phone = $data['guardian_phone'];
                    $relative->save();
                }

                if ($data['status'] === 'active') {
                    $enroll = new StudentEnroll();
                    $enroll->student_id = $student->id;
                    $enroll->matricule = $student->student_id;
                    $enroll->program_id = $data['program_id'];
                    $enroll->session_id = $this->currentSession->id;
                    $enroll->semester_id = $data['semester_id'];
                    $enroll->section_id = $data['section_id'];
                    $enroll->status = '1';
                    $enroll->migration_batch_id = $batch->id;
                    $enroll->created_by = $userId;
                    $enroll->save();
                    $created['enrolments']++;

                    // That semester's compulsory and university-requirement
                    // courses; electives are added by the student or on Add/Drop.
                    $list = EnrollSubject::where('program_id', $data['program_id'])->where('semester_id', $data['semester_id'])
                        ->where('section_id', $data['section_id'])->first();
                    if ($list) {
                        $enroll->subjects()->sync($list->subjects()->whereIn('subject_type', [1, 2])->pluck('subjects.id')->all());
                    }

                    $enroll->loadMissing('semester');
                    $fees = app(\App\Services\AnnualFeeAssignment::class)->assign($enroll, $userId);
                    foreach ($fees['created'] ?? [] as $fee) {
                        $created['fees']++;
                        $created['fee_total'] += (float) $fee->fee_amount;
                    }
                }

                $created[$data['status']]++;
            }

            $batch->summary = $created + ['skipped' => $report['counts']['skip'], 'warnings' => $report['counts']['warnings']];
            $batch->save();

            return $batch;
        });
    }

    /** One row: its values read, and what would happen to it. */
    private function judge(array $raw, int $line): array
    {
        $value = fn (string $key) => ($v = trim((string) ($raw[$key] ?? ''))) === '' ? null : $v;
        $errors = [];
        $warnings = [];

        $matricule = $value('matricule') !== null ? strtoupper(preg_replace('/\s+/', '', $value('matricule'))) : null;
        $surname = $value('surname') !== null ? mb_strtoupper(preg_replace('/\s+/', ' ', $value('surname'))) : null;
        $firstNames = $value('first_names') !== null ? preg_replace('/\s+/', ' ', $value('first_names')) : null;

        foreach (['matricule' => $matricule, 'surname' => $surname, 'first_names' => $firstNames] as $key => $v) {
            if ($v === null) {
                $errors[] = __(':column is empty.', ['column' => $key]);
            }
        }

        $gender = $this->sex($value('sex'));
        if ($gender === null) {
            $errors[] = __('sex must be M or F.');
        }

        $dob = SheetReader::date($value('date_of_birth'));
        if ($dob === null) {
            $errors[] = $value('date_of_birth') === null
                ? __('date_of_birth is empty.')
                : __('date_of_birth ":value" is not a date. Write it day first, like 18/09/2002.', ['value' => $value('date_of_birth')]);
        } else {
            $age = Carbon::parse($dob)->age;
            if ($age < 14 || $age > 70) {
                $warnings[] = __('date_of_birth makes them :age years old. Check it.', ['age' => $age]);
            }
        }

        $email = $value('email') !== null ? mb_strtolower($value('email')) : null;
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = __('email ":value" is not an e-mail address.', ['value' => $email]);
        }

        $program = $this->programme($value('programme'));
        if ($value('programme') !== null && !$program) {
            $errors[] = __('programme ":value" is not one of the codes on the Codes sheet.', ['value' => $value('programme')]);
        } elseif ($value('programme') === null) {
            $errors[] = __('programme is empty.');
        }

        $intakeYear = $value('intake_year');
        if ($intakeYear !== null && preg_match('/(19|20)\d{2}/', $intakeYear, $m)) {
            $intakeYear = $m[0];
        } else {
            $errors[] = $intakeYear === null ? __('intake_year is empty.') : __('intake_year ":value" is not a year.', ['value' => $intakeYear]);
            $intakeYear = null;
        }

        $status = $this->status($value('status'));
        if ($status === null) {
            $errors[] = __('status must be active, graduated or left.');
        }

        $semesterId = null;
        $sectionId = null;
        $semesterTitle = null;
        if ($status === 'active') {
            if ($value('current_semester') === null) {
                $errors[] = __('current_semester is needed for a current student, like Y2 S1.');
            } elseif ($program) {
                $semester = $this->semester($value('current_semester'), $program);
                if (!$semester) {
                    $errors[] = __('current_semester ":value" is not a semester of :programme.', ['value' => $value('current_semester'), 'programme' => $program->title]);
                } else {
                    $semesterId = $semester->id;
                    $semesterTitle = $semester->title;
                    $sectionId = $this->section($program->id, $semester->id);
                    if (!$sectionId) {
                        $errors[] = __(':programme has no section for :semester. Set it up under Academic > Sections.', ['programme' => $program->title, 'semester' => $semester->title]);
                    }
                }
            }
        }

        $leftYear = null;
        if ($status === 'left') {
            if ($value('left_year') !== null && preg_match('/(19|20)\d{2}/', $value('left_year'), $m)) {
                $leftYear = $m[0];
            } else {
                $errors[] = __('left_year is needed for a student who left.');
            }
            if ($value('left_reason') === null) {
                $warnings[] = __('No left_reason given.');
            }
        }

        // Against the records.
        $outcome = $errors === [] ? 'create' : 'error';
        $existingStudent = null;
        if ($matricule !== null) {
            $existingStudent = app(\App\Services\Admission\ReturningStudent::class)->studentByMatricule($matricule);
            if ($existingStudent) {
                $samePerson = $surname !== null && $dob !== null
                    && mb_strtoupper(trim($existingStudent->last_name)) === $surname
                    && $existingStudent->dob && Carbon::parse($existingStudent->dob)->toDateString() === $dob;
                if ($samePerson) {
                    $outcome = $errors === [] ? 'skip' : 'error';
                } else {
                    $errors[] = __('matricule :matricule already belongs to :name.', [
                        'matricule' => $matricule,
                        'name' => trim($existingStudent->first_name . ' ' . $existingStudent->last_name),
                    ]);
                    $outcome = 'error';
                }
            }
        }

        if ($outcome === 'create' && $dob !== null && $surname !== null && $firstNames !== null) {
            $twin = Student::whereDate('dob', $dob)
                ->whereRaw('UPPER(TRIM(last_name)) = ?', [$surname])
                ->whereRaw('LOWER(TRIM(first_name)) = ?', [mb_strtolower($firstNames)])
                ->first();
            if ($twin) {
                $warnings[] = __('A student with the same name and date of birth is already here, as :matricule. Check this is a different person.', ['matricule' => $twin->student_id]);
            }
        }

        if ($email !== null && $outcome !== 'skip') {
            $owner = Student::whereRaw('LOWER(email) = ?', [$email])->first();
            if ($owner) {
                $errors[] = __('email :email is already used by :name.', ['email' => $email, 'name' => trim($owner->first_name . ' ' . $owner->last_name)]);
                $outcome = 'error';
            }
        }

        return [
            'line' => $line,
            'outcome' => $errors !== [] ? 'error' : $outcome,
            'errors' => $errors,
            'warnings' => $warnings,
            'data' => [
                'matricule' => $matricule,
                'surname' => $surname,
                'first_names' => $firstNames,
                'gender' => $gender,
                'dob' => $dob,
                'email' => $email,
                'phone' => $value('phone'),
                'nationality' => $value('nationality'),
                'national_id' => $value('national_id'),
                'address' => $value('address'),
                'program_id' => optional($program)->id,
                'program' => optional($program)->title,
                'intake_year' => $intakeYear,
                'status' => $status,
                'semester_id' => $semesterId,
                'semester' => $semesterTitle,
                'section_id' => $sectionId,
                'left_year' => $leftYear,
                'left_reason' => $value('left_reason'),
                'guardian_name' => $value('guardian_name'),
                'guardian_phone' => $value('guardian_phone'),
            ],
        ];
    }

    /** The same matricule or e-mail twice in one file blocks both rows. */
    private function duplicatesWithinFile(array &$rows): void
    {
        foreach (['matricule' => __('matricule'), 'email' => __('email')] as $key => $label) {
            $seen = [];
            foreach ($rows as $i => $row) {
                $v = $row['data'][$key];
                if ($v !== null) {
                    $seen[$v][] = $i;
                }
            }
            foreach ($seen as $v => $indexes) {
                if (count($indexes) < 2) {
                    continue;
                }
                $lines = implode(', ', array_map(fn ($i) => $rows[$i]['line'], $indexes));
                foreach ($indexes as $i) {
                    $rows[$i]['errors'][] = __('The same :what :value is on rows :lines.', ['what' => $label, 'value' => $v, 'lines' => $lines]);
                    $rows[$i]['outcome'] = 'error';
                }
            }
        }
    }

    private function sex(?string $value): ?int
    {
        $v = mb_strtolower(trim((string) $value));

        return in_array($v, ['m', 'male', 'masculin', 'h', 'homme', 'boy'], true) ? 1
            : (in_array($v, ['f', 'female', 'feminin', 'féminin', 'femme', 'girl'], true) ? 2 : null);
    }

    private function status(?string $value): ?string
    {
        $v = mb_strtolower(trim((string) $value));
        $map = [
            'active' => ['active', 'actif', 'current', 'studying', 'en cours', 'enrolled'],
            'graduated' => ['graduated', 'graduate', 'diplome', 'diplômé', 'diplômée', 'alumni', 'passed out', 'completed'],
            'left' => ['left', 'parti', 'withdrew', 'withdrawn', 'dismissed', 'abandon', 'exclu', 'dropped out', 'transferred out'],
        ];
        foreach ($map as $status => $words) {
            if (in_array($v, $words, true)) {
                return $status;
            }
        }

        return null;
    }

    private ?\Illuminate\Support\Collection $programmes = null;

    private function programme(?string $value): ?Program
    {
        if ($value === null) {
            return null;
        }
        $this->programmes ??= Program::all();
        $v = mb_strtolower(trim($value));

        return $this->programmes->first(fn ($p) => mb_strtolower(trim((string) $p->shortcode)) === $v)
            ?? $this->programmes->first(fn ($p) => mb_strtolower(trim((string) $p->title)) === $v);
    }

    /** "Y2 S1", "Year 2 Semester 1", "2/1", "Y2S2", "Year 1 first" -> that regular semester of the programme. */
    private function semester(string $value, Program $program): ?Semester
    {
        $v = mb_strtolower($value);
        if (!preg_match('/(\d)\D*?(?:(\d)|(first|second|premier|1er|deuxi|second))/u', $v, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $type = !empty($m[2]) ? (int) $m[2] : (in_array($m[3], ['first', 'premier', '1er'], true) ? 1 : 2);
        if (!in_array($type, [1, 2], true)) {
            return null;
        }

        return Semester::where('year', (string) $year)->where('semester_type', $type)->where('is_resit', 0)->where('status', 1)
            ->whereHas('programs', fn ($q) => $q->where('programs.id', $program->id))
            ->orderBy('id')
            ->first();
    }

    private function section(int $programId, int $semesterId): ?int
    {
        $ids = DB::table('program_semester_sections')->where('program_id', $programId)->where('semester_id', $semesterId)->pluck('section_id');
        if ($ids->isEmpty()) {
            return null;
        }
        $all = DB::table('sections')->whereIn('id', $ids)->whereRaw('LOWER(title) = ?', ['all'])->value('id');

        return (int) ($all ?: $ids->first());
    }

    /** The batch named after the intake year, made if the school has none yet. */
    private function intakeBatch(string $year, int $programId, array &$made): Batch
    {
        $batch = Batch::where('title', $year)->first();
        if (!$batch) {
            $batch = new Batch();
            $batch->title = $year;
            $batch->start_date = $year . '-10-01';
            $batch->status = 1;
            $batch->save();
            $made[] = $year;
        }
        if (!$batch->programs()->where('programs.id', $programId)->exists()) {
            $batch->programs()->attach($programId);
        }

        return $batch;
    }
}
