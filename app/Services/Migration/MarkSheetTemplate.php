<?php

namespace App\Services\Migration;

use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;

/**
 * The mark sheet for one programme, recorded year and semester: the cohort
 * already listed, one column per course of that semester (code and credits),
 * and a column for the semester GPA as printed on the old result slip.
 */
class MarkSheetTemplate
{
    public function __construct(private MarkSheetImporter $importer)
    {
    }

    public function bytes(Program $program, Session $session, Semester $semester): string
    {
        $courses = $this->importer->courses($program, $semester);
        $students = $this->importer->cohort($program, $session, $semester);

        $headings = array_merge(
            ['matricule', 'name'],
            $courses->map(fn ($c) => $c->code . ' (' . rtrim(rtrim(number_format((float) $c->credit_hour, 1, '.', ''), '0'), '.') . ' cr)')->all(),
            ['semester_gpa_as_printed']
        );
        $rows = $students->map(fn ($s) => array_merge(
            [StudentMatricule::forProgramme($s, $program->id), trim($s->last_name . ' ' . $s->first_name)],
            array_fill(0, $courses->count() + 1, '')
        ))->all();

        $title = $program->title . ' - ' . $session->title . ' - ' . $semester->title;

        return (new TemplateBook())
            ->readMe('Mark sheet: ' . $title, [
                'One row per student, one column per course. Write each student\'s FINAL mark for the course.',
                'Upload under Admission > Data migration > Mark sheets, saying whether the marks are out of 20 or out of 100.',
                'Leave a cell empty if the student did not take that course this semester. Write ABS if they were registered but absent (it counts as a fail).',
                'The students listed are this programme\'s intake that was in this year of study. Add any other student by matricule (a repeater); delete rows of students who were not here that semester.',
                'semester_gpa_as_printed is optional: the GPA on the old result slip. It is only compared with the computed GPA before go-live.',
                'Nothing is shown to students until the Registrar verifies the sheet. Until then a corrected sheet can simply be uploaded again.',
            ])
            ->fillIn($headings, $rows, 2)
            ->codes(array_merge([['Course code', 'Course', 'Credits']], $courses->map(fn ($c) => [$c->code, $c->title, (string) $c->credit_hour])->all()))
            ->bytes();
    }
}
