<?php

namespace App\Services\Migration;

use App\Models\MigrationBatch;
use App\Models\Program;
use App\Models\StudentGraduation;
use App\Services\Academic\ProgrammeResults;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Graduations file: one row per graduation, as the school recorded it.
 *
 * Each row becomes a graduation record for that programme - the year, the
 * CGPA as printed (and as the system computes it from the migrated results,
 * for the reconciliation report), the class of degree and the certificate
 * number. The student is marked as graduated. Results come from the mark
 * sheets; import those first, so the computed CGPA is there to compare.
 */
class GraduationsImporter
{
    public const COLUMNS = ['matricule*', 'programme*', 'graduation_year*', 'graduation_date', 'cgpa_as_printed', 'class_of_degree', 'certificate_number'];

    private const ALIASES = [
        'student_id' => 'matricule', 'mat' => 'matricule', 'program' => 'programme', 'filiere' => 'programme',
        'year' => 'graduation_year', 'annee' => 'graduation_year', 'year_of_graduation' => 'graduation_year',
        'date' => 'graduation_date', 'cgpa' => 'cgpa_as_printed', 'mgp' => 'cgpa_as_printed', 'class' => 'class_of_degree', 'mention' => 'class_of_degree',
        'certificate' => 'certificate_number', 'certificate_no' => 'certificate_number', 'numero_diplome' => 'certificate_number',
    ];

    public function __construct(private ProgrammeResults $results)
    {
    }

    public function check(string $path, string $originalName): array
    {
        [$headers, $rows] = SheetReader::read($path, $originalName, self::ALIASES);
        $missing = array_values(array_diff(['matricule', 'programme', 'graduation_year'], $headers));
        if ($missing !== []) {
            return ['rows' => [], 'counts' => [], 'problems' => [__('The file has no column for: :columns. Start from the template.', ['columns' => implode(', ', $missing)])], 'can_import' => false];
        }

        $finder = app(\App\Services\Admission\ReturningStudent::class);
        $programmes = Program::all();
        $judged = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $d = SheetReader::combine($headers, $row);
            $errors = [];
            $warnings = [];
            $matricule = strtoupper(preg_replace('/\s+/', '', (string) ($d['matricule'] ?? '')));
            $student = $matricule !== '' ? $finder->studentByMatricule($matricule) : null;
            $code = mb_strtolower(trim((string) ($d['programme'] ?? '')));
            $program = $programmes->first(fn ($p) => mb_strtolower(trim((string) $p->shortcode)) === $code)
                ?? $programmes->first(fn ($p) => mb_strtolower(trim((string) $p->title)) === $code);

            if (!$student) {
                $errors[] = $matricule === '' ? __('matricule is empty.') : __('No student has the matricule :matricule.', ['matricule' => $matricule]);
            }
            if (!$program) {
                $errors[] = __('programme ":value" is not one of the codes.', ['value' => $d['programme'] ?? '']);
            }
            if ($student && $program && (int) $student->program_id !== $program->id && !$student->studentEnrolls()->where('program_id', $program->id)->exists()) {
                $errors[] = __(':name is not a student of :programme.', ['name' => trim($student->first_name . ' ' . $student->last_name), 'programme' => $program->title]);
            }
            if ($student && (string) $student->status === '1' && $program && $student->studentEnrolls()->where('program_id', $program->id)->where('status', '1')->exists()) {
                $errors[] = __(':name is still studying :programme.', ['name' => trim($student->first_name . ' ' . $student->last_name), 'programme' => $program->title]);
            }

            $year = null;
            if (preg_match('/(19|20)\d{2}/', (string) ($d['graduation_year'] ?? ''), $m)) {
                $year = $m[0];
            } else {
                $errors[] = __('graduation_year is not a year.');
            }
            $date = SheetReader::date($d['graduation_date'] ?? null);
            if (trim((string) ($d['graduation_date'] ?? '')) !== '' && $date === null) {
                $errors[] = __('graduation_date is not a date. Write it day first.');
            }
            $cgpa = SheetReader::number($d['cgpa_as_printed'] ?? null);
            if (trim((string) ($d['cgpa_as_printed'] ?? '')) !== '' && ($cgpa === null || $cgpa < 0 || $cgpa > 5)) {
                $errors[] = __('cgpa_as_printed ":value" is not a CGPA.', ['value' => $d['cgpa_as_printed']]);
                $cgpa = null;
            }

            $outcome = $errors ? 'error' : 'create';
            $computed = null;
            if (!$errors) {
                if (StudentGraduation::where('student_id', $student->id)->where('program_id', $program->id)->exists()) {
                    $outcome = 'skip';
                } else {
                    $summary = $this->results->summary($student, $program->id);
                    $computed = $summary['cgpa'];
                    if ($computed === null) {
                        $warnings[] = __('No verified results yet for this programme: the computed CGPA will be empty.');
                    } elseif ($cgpa !== null && abs($computed - $cgpa) > 0.05) {
                        $warnings[] = __('Printed CGPA :printed, computed :computed.', ['printed' => number_format($cgpa, 2), 'computed' => number_format($computed, 2)]);
                    }
                }
                $seen[$student->id . '-' . $program->id][] = $index + 2;
            }

            $judged[] = [
                'line' => $index + 2, 'outcome' => $outcome, 'errors' => $errors, 'warnings' => $warnings,
                'student_id' => optional($student)->id, 'name' => $student ? trim($student->last_name . ' ' . $student->first_name) : '',
                'matricule' => $matricule, 'program_id' => optional($program)->id, 'program' => optional($program)->title,
                'year' => $year, 'date' => $date, 'cgpa' => $cgpa, 'computed' => $computed,
                'class' => trim((string) ($d['class_of_degree'] ?? '')) ?: null,
                'certificate' => trim((string) ($d['certificate_number'] ?? '')) ?: null,
            ];
        }

        foreach ($seen as $lines) {
            if (count($lines) > 1) {
                foreach ($judged as &$row) {
                    if (in_array($row['line'], $lines, true)) {
                        $row['errors'][] = __('The same graduation is on rows :lines.', ['lines' => implode(', ', $lines)]);
                        $row['outcome'] = 'error';
                    }
                }
                unset($row);
            }
        }

        $counts = ['create' => 0, 'skip' => 0, 'error' => 0, 'warnings' => 0];
        foreach ($judged as $row) {
            $counts[$row['outcome']]++;
            $counts['warnings'] += count($row['warnings']);
        }

        return ['rows' => $judged, 'counts' => $counts, 'problems' => [], 'can_import' => $counts['error'] === 0 && $counts['create'] > 0];
    }

    public function import(string $path, string $originalName, string $storedPath, ?int $userId): MigrationBatch
    {
        $report = $this->check($path, $originalName);
        if (!$report['can_import']) {
            throw new RuntimeException(__('The file no longer passes its checks. Upload it again to see why.'));
        }

        return DB::transaction(function () use ($report, $originalName, $storedPath, $userId) {
            $batch = MigrationBatch::create([
                'type' => MigrationBatch::TYPE_GRADUATIONS,
                'status' => MigrationBatch::STATUS_IMPORTED,
                'file_name' => $originalName,
                'stored_path' => $storedPath,
                'created_by' => $userId,
            ]);
            $made = 0;
            foreach ($report['rows'] as $row) {
                if ($row['outcome'] !== 'create') {
                    continue;
                }
                $student = \App\Models\Student::find($row['student_id']);
                $summary = $this->results->summary($student, $row['program_id']);
                StudentGraduation::create([
                    'student_id' => $student->id,
                    'program_id' => $row['program_id'],
                    'matricule' => StudentMatricule::forProgramme($student, $row['program_id']),
                    'graduation_year' => $row['year'],
                    'graduated_on' => $row['date'],
                    'cgpa_printed' => $row['cgpa'],
                    'cgpa_computed' => $summary['cgpa'],
                    'credits_earned' => $summary['credits_earned'],
                    'class_of_degree' => $row['class'],
                    'certificate_number' => $row['certificate'],
                    'source' => StudentGraduation::SOURCE_MIGRATED,
                    'migration_batch_id' => $batch->id,
                    'created_by' => $userId,
                ]);
                // Graduated, unless still studying another programme.
                if (!$student->studentEnrolls()->where('status', '1')->exists()) {
                    $student->forceFill(['status' => '2'])->save();
                }
                $made++;
            }
            $batch->summary = ['graduations' => $made, 'skipped' => $report['counts']['skip'], 'warnings' => $report['counts']['warnings']];
            $batch->save();

            return $batch;
        });
    }

    public function templateBytes(): string
    {
        $programmes = Program::where('status', 1)->orderBy('title')->get();

        return (new TemplateBook())
            ->readMe('Graduations: one row per graduation', [
                'One row per student per programme they graduated from. The student must already be imported (Students file), with their results (mark sheets).',
                'cgpa_as_printed is the CGPA on the old certificate or transcript; the system compares it with the CGPA it computes from the imported results.',
                'certificate_number is kept for certificate verification.',
            ], [
                'matricule*' => 'The student\'s matricule on that programme.',
                'programme*' => 'A programme code from the Codes sheet.',
                'graduation_year*' => 'e.g. 2023.',
                'graduation_date' => 'Optional, day first: 15/07/2023.',
                'cgpa_as_printed' => 'Optional, e.g. 3.21.',
                'class_of_degree' => 'Optional, as printed: Upper credit, Distinction...',
                'certificate_number' => 'Optional, as printed.',
            ])
            ->fillIn(self::COLUMNS, [['PAX21MBH003', optional($programmes->first())->shortcode ?? '', '2023', '15/07/2023', '3.21', 'Upper credit', 'HND/2023/0412']])
            ->codes(array_merge([['Programme code', 'Programme']], $programmes->map(fn ($p) => [$p->shortcode, $p->title])->all()))
            ->bytes();
    }
}
