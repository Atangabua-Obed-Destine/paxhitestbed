{{--
    Everything the transcript page is made of, shared by the three views
    that show one: download, print, and the bulk print of many.

    They were near-identical copies of ~870 lines before this - the two that
    existed differed by nine, all of them in the closing script block - so a
    fix applied to one silently missed the other. A bulk view would have made
    that three.
--}}
@php
    // Resolve enrollment
    if (!isset($currentEnroll)) {
        $currentEnroll = \App\Models\StudentEnroll::where('student_id', $row->id)
            ->with('program')
            ->orderBy('id', 'desc')
            ->first();
    }
    if (!isset($selectedProgramId)) {
        $selectedProgramId = $currentEnroll ? $currentEnroll->program_id : $row->program_id;
    }

    // A passed resit shown against the semester the course was first taken —
    // off unless the school turned it on under Transcript → Marksheet Setting.
    // It reports nothing when off, so everything below reads as it always did.
    $transcriptEnrolls = collect($row->studentEnrolls)->filter(
        fn ($enroll) => $enroll->program_id == $selectedProgramId && $enroll->matricule == $currentEnroll->matricule
    );
    $resitOverride = app(\App\Services\Academic\TranscriptResitOverride::class)->build($transcriptEnrolls, $grades);

    // Pre-compute CGPA
    $total_credits = 0;
    $total_cgpa = 0;
    $total_credits_earned = 0;
    $total_courses = 0;
    $starting_year = '';
    $ending_year = '';
    $unique_courses = [];

    foreach ($row->studentEnrolls as $item) {
        if ($item->program_id != $selectedProgramId || $item->matricule != $currentEnroll->matricule) continue;

        // Credits brought from a previous school are not a year spent here.
        if ($item->session && !$item->is_transfer_credit) {
            if (!$starting_year) $starting_year = $item->session->title;
            $ending_year = $item->session->title;
        }

        if (isset($item->subjectMarks)) {
            foreach ($item->subjectMarks as $mark) {
                // The resit row moved into its original semester, so counting it
                // here as well would count the course twice.
                if ($resitOverride->isHidden($item->id, $mark->subject_id)) continue;

                $mark = $resitOverride->replacementFor($item->id, $mark->subject_id) ?? $mark;

                if ($mark->is_visible_to_student) {
                    $marks_per = round($mark->total_marks);
                    $credit = $mark->subject->credit_hour;

                    foreach ($grades as $grade) {
                        if ($marks_per >= $grade->min_mark && $marks_per <= $grade->max_mark) {
                            $total_cgpa += ($grade->point * $credit);
                            $total_credits += $credit;
                            if ($grade->point > 0) $total_credits_earned += $credit;
                            if (!isset($unique_courses[$mark->subject_id])) {
                                $unique_courses[$mark->subject_id] = true;
                                $total_courses++;
                            }
                            break;
                        }
                    }
                }
            }
        }
    }

    $safe_credits = $total_credits > 0 ? $total_credits : 1;
    $com_gpa = $total_cgpa / $safe_credits;

    // Academic standing
    if ($com_gpa >= 3.6) $standing = 'First Class (Distinction)';
    elseif ($com_gpa >= 3.0) $standing = 'Second Class Upper';
    elseif ($com_gpa >= 2.5) $standing = 'Second Class Lower';
    elseif ($com_gpa >= 2.0) $standing = 'Third Class';
    elseif ($com_gpa >= 1.0) $standing = 'Pass';
    elseif ($total_courses > 0) $standing = 'Fail';
    else $standing = 'N/A';

    // Semester items, in the order a transcript prints them rather than the
    // order the enrolments were raised: a resit sits directly behind the
    // semester it shadows.
    // "Only semesters with published marks": a transcript printed mid-year
    // leaves off the semester still being taught, instead of listing its
    // courses with a dash in every column. Off unless asked for (?published_only=1).
    // The GPA, credits and the verification snapshot are unchanged by it: they
    // only ever count published marks, so the semester left off adds nothing.
    $publishedOnly = $publishedOnly ?? request()->boolean('published_only');
    $publishedKeys = [];
    foreach ($transcriptEnrolls as $enroll) {
        if (!isset($enroll->session) || !isset($enroll->semester)) continue;
        foreach ($enroll->subjectMarks ?? [] as $mark) {
            if ($resitOverride->isHidden($enroll->id, $mark->subject_id)) continue;
            $mark = $resitOverride->replacementFor($enroll->id, $mark->subject_id) ?? $mark;
            if ($mark->is_visible_to_student) {
                $publishedKeys[$enroll->session->title . '|' . $enroll->semester->title] = true;
                break;
            }
        }
    }

    $semester_items = [];
    $semester_keys = [];
    foreach (app(\App\Services\Academic\TranscriptSemesterOrder::class)->sort($row->studentEnrolls) as $enroll) {
        if (isset($enroll->session) && isset($enroll->semester) && isset($enroll->section) && $enroll->program_id == $selectedProgramId && $enroll->matricule == $currentEnroll->matricule) {
            // A resit semester whose every course moved into the semester it
            // belongs to has nothing left to show, so it is left off entirely
            // rather than printed as an empty heading.
            if ($resitOverride->isEnabled() && optional($enroll->semester)->is_resit && !$resitOverride->hasVisibleRows($enroll)) {
                continue;
            }

            $key = $enroll->session->title . '|' . $enroll->semester->title;
            if ($publishedOnly && !isset($publishedKeys[$key])) {
                continue;
            }
            if (!in_array($key, $semester_keys)) {
                $semester_items[] = [$enroll->session->title, $enroll->semester->title, $enroll->section->title];
                $semester_keys[] = $key;
            }
        }
    }

    // The Academic Year line covers only the years the transcript shows.
    if ($publishedOnly && $semester_items) {
        $shownYears = collect($semester_items)->pluck(0)->sort()->values();
        $starting_year = $shownYears->first();
        $ending_year = $shownYears->last();
    }
@endphp

<div class="tp-page printable">
    @php
        // The site title from Settings, so the watermark follows the
        // institution rather than being written into the markup. Sized down for
        // longer names, which otherwise fill the page corner to corner.
        // "Without letterhead": for students of a partner university studying
        // here, whose transcripts are sent to that university. This school's
        // name comes off the page -- letterhead and watermark -- and the
        // letterhead's space is kept blank for the other university's headed
        // paper. The QR verification stays, so the marks can still be checked.
        $noLetterhead = $noLetterhead ?? request()->boolean('no_letterhead');
        $watermark = $noLetterhead ? '' : trim((string) institution_name());
        $watermarkSize = mb_strlen($watermark) > 34 ? 34 : (mb_strlen($watermark) > 22 ? 44 : 56);
    @endphp

    {{-- The watermark, one per sheet of paper.

         It is a direct child of the page rather than part of the record, and
         in print it is position:fixed, which is the only arrangement that puts
         one on every page. Two others were tried against the printed PDF and
         measured: stretched over the whole record (what it used to be) it
         straddled the fold and page 2 got none, and inside the repeated header
         Chrome clips it to the table fragment, so page 2 got two thirds of one
         sliced off down the diagonal.

         The bulk print is why fixed is not simply right either -- see the rule
         that hides all but the first in admin/marksheet/bulk.blade.php. --}}
    @if($watermark !== '')
    <div class="tp-watermark" aria-hidden="true">
        <span style="font-size: {{ $watermarkSize }}px;">{{ $watermark }}</span>
    </div>
    @endif

    {{-- The sheet is a table so that the letterhead can be its <thead>.

         A table header is drawn again at the top of every page the table
         breaks onto, so a transcript that runs to two or three sheets carries
         its letterhead on each of them. Nothing else about the record changes:
         the whole of it sits in the single body cell below.

         position:fixed repeats too, and is wrong here. The bulk print puts
         many transcripts in one document, and one fixed band per transcript
         would stack every student's letterhead on top of every page of the
         run. A <thead> belongs to its own table, so each transcript repeats
         only its own. --}}
    <table class="tp-sheet">
        {{-- Without the letterhead the sheet has no header at all, so the
             transcript starts at the top of the page. (It first kept a blank
             band of the letterhead's height; the school preferred it gone.) --}}
        @unless($noLetterhead)
        <thead>
            <tr>
                <td class="tp-sheet-head">
                    {{-- Letterhead, configured under Academic → Letterhead. Was a hardcoded
                         filename, so changing it meant editing this view. --}}
                    {{-- forPdf must stay false: this page is rendered by the browser, not by
                         dompdf. With it true the letterhead's image src becomes a local
                         filesystem path (C:\xampp\...), which dompdf can read and a browser
                         cannot — so the logo silently failed to load. --}}
                    @include('partials.letterhead', ['forPdf' => false])
                </td>
            </tr>
        </thead>
        @endunless
        <tbody>
            <tr>
                <td class="tp-sheet-body">

    <div class="tp-content">

        {{-- Document Title --}}
        <div class="tp-doc-title">
            <h2>Academic Transcript</h2>
            <div class="tp-doc-subtitle">Official Record of Academic Achievement</div>
        </div>

        {{-- Student Information --}}
        @php
            // The national exam code CNOENC issued this student, shown
            // only once it has been recorded (Admission → HND Exam
            // Codes). A student who changed programme keeps the code of
            // the programme this transcript is for. Two years of HND
            // means two codes, so each is shown against its level.
            $examCodes = \App\Models\StudentExamCode::where('student_id', $row->id)
                ->where(function ($query) use ($selectedProgramId) {
                    $query->where('program_id', $selectedProgramId)->orWhereNull('program_id');
                })
                ->orderBy('level')->get();
        @endphp
        @if((bool) optional($marksheet ?? null)->landscape)
        {{-- On its side the page is 87mm shorter, so the details take two
             wide rows instead of five narrow ones: the height saved goes to
             the marks, which is what keeps a student's transcript on one
             sheet. Same fields, in the same order of importance. --}}
        @php
            $gender = [1 => __('gender_male'), 2 => __('gender_female'), 3 => __('gender_other')][(int) $row->gender] ?? '';
            $infoFields = [
                [__('Matriculation Number'), '<span class="tp-matricule">' . e($currentEnroll->matricule ?? $row->student_id) . '</span>'],
                [__('field_name'), e(strtoupper($row->first_name . ' ' . $row->last_name))],
                [__('field_program'), e($currentEnroll->program->title ?? $row->program->title ?? 'N/A')],
                [__('field_batch'), e(optional($row->batchFor($selectedProgramId ?? null))->title ?? 'N/A')],
            ];
            if ($examCodes->isNotEmpty()) {
                $infoFields[] = [__('HND Exam Code'), $examCodes->count() === 1
                    ? '<span class="tp-matricule">' . e($examCodes->first()->code) . '</span>'
                    : e($examCodes->map(fn ($c) => __('Level :level', ['level' => $c->level]) . ': ' . $c->code)->implode('   '))];
            }
            $infoFields[] = [__('field_gender'), e($gender)];
            $infoFields[] = [__('field_dob'), e(date($setting->date_format ?? 'd-m-Y', strtotime($row->dob)))];
            $infoFields[] = [__('Academic Year'), e($starting_year) . ($ending_year && $ending_year !== $starting_year ? ' &ndash; ' . e($ending_year) : '')];
            $infoFields[] = ['Date Issued', e(date('j F Y'))];
            if ($row->nationality) {
                $infoFields[] = ['Nationality', e($row->nationality)];
            }
            $perRow = (int) ceil(count($infoFields) / 2);
        @endphp
        <div class="tp-info-section tp-info-wide">
            <div class="tp-info-grid">
                @foreach(array_chunk($infoFields, $perRow) as $infoRow)
                <div class="tp-info-row">
                    @foreach($infoRow as [$infoLabel, $infoValue])
                    <div class="tp-info-cell tp-info-label">{{ $infoLabel }}</div>
                    <div class="tp-info-cell tp-info-value{{ $infoLabel === __('field_program') ? ' tp-info-wrap' : '' }}">{!! $infoValue !!}</div>
                    @endforeach
                    {{-- Empty, not absent: the cells keep the columns lined up. --}}
                    @for($i = count($infoRow); $i < $perRow; $i++)
                    <div class="tp-info-cell"></div><div class="tp-info-cell"></div>
                    @endfor
                </div>
                @endforeach
            </div>
        </div>
        @else
        <div class="tp-info-section">
            <div class="tp-info-grid">
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">{{ __('Matriculation Number') }}</div>
                    <div class="tp-info-cell tp-info-value"><span class="tp-matricule">{{ $currentEnroll->matricule ?? $row->student_id }}</span></div>
                    <div class="tp-info-cell tp-info-label">{{ __('field_program') }}</div>
                    <div class="tp-info-cell tp-info-value">{{ $currentEnroll->program->title ?? $row->program->title ?? 'N/A' }}</div>
                </div>
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">{{ __('field_name') }}</div>
                    <div class="tp-info-cell tp-info-value">{{ strtoupper($row->first_name . ' ' . $row->last_name) }}</div>
                    <div class="tp-info-cell tp-info-label">{{ __('field_batch') }}</div>
                    <div class="tp-info-cell tp-info-value">{{ optional($row->batchFor($selectedProgramId ?? null))->title ?? 'N/A' }}</div>
                </div>
                @if($examCodes->isNotEmpty())
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">{{ __('HND Exam Code') }}</div>
                    <div class="tp-info-cell tp-info-value">
                        @if($examCodes->count() === 1)
                            <span class="tp-matricule">{{ $examCodes->first()->code }}</span>
                        @else
                            {{ $examCodes->map(fn ($c) => __('Level :level', ['level' => $c->level]) . ': ' . $c->code)->implode('   ') }}
                        @endif
                    </div>
                    {{-- Empty, not absent: the cells hold the column widths so
                         this row lines up with the ones above it. --}}
                    <div class="tp-info-cell"></div>
                    <div class="tp-info-cell"></div>
                </div>
                @endif
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">{{ __('field_gender') }}</div>
                    <div class="tp-info-cell tp-info-value">
                        @if($row->gender == 1) {{ __('gender_male') }}
                        @elseif($row->gender == 2) {{ __('gender_female') }}
                        @elseif($row->gender == 3) {{ __('gender_other') }}
                        @endif
                    </div>
                    <div class="tp-info-cell tp-info-label">{{ __('Academic Year') }}</div>
                    <div class="tp-info-cell tp-info-value">{{ $starting_year }}@if($ending_year && $ending_year !== $starting_year) &ndash; {{ $ending_year }}@endif</div>
                </div>
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">{{ __('field_dob') }}</div>
                    <div class="tp-info-cell tp-info-value">{{ date($setting->date_format ?? 'd-m-Y', strtotime($row->dob)) }}</div>
                    {{-- Ending year removed: it repeated the starting year on
                         every record here, and a transcript is issued against a
                         date rather than a closed period. The date it was
                         issued takes the slot so the row is not left half
                         empty. --}}
                    <div class="tp-info-cell tp-info-label">Date Issued</div>
                    <div class="tp-info-cell tp-info-value">{{ date('j F Y') }}</div>
                </div>
                @if($row->nationality)
                <div class="tp-info-row">
                    <div class="tp-info-cell tp-info-label">Nationality</div>
                    <div class="tp-info-cell tp-info-value">{{ $row->nationality }}</div>
                    {{-- Empty, not absent: the cells hold the column widths so
                         this row lines up with the ones above it. --}}
                    <div class="tp-info-cell"></div>
                    <div class="tp-info-cell"></div>
                </div>
                @endif
            </div>
        </div>
        @endif

        {{-- Grading Scale: above the results, so the reader knows what a grade
             means before meeting one. The totals follow the table instead. --}}
        <div class="tp-grade-scale tp-grade-scale-top">
            <div class="tp-grade-scale-title">Grading Scale</div>
            <div class="tp-grade-scale-grid">
                @foreach($grades as $grade)
                <div class="tp-grade-scale-item">
                    <span class="tp-gs-grade">{{ $grade->title }}</span>
                    <span class="tp-gs-point">({{ number_format($grade->point, 1) }})</span>
                    <span class="tp-gs-range">{{ number_format($grade->min_mark, 0) }}-{{ number_format($grade->max_mark, 0) }}%</span>
                </div>
                @endforeach
            </div>
        </div>

        {{-- Academic Records Table --}}
        @php
            // Two-up only earns its place with more than one semester to pair.
            $tpLandscape = (bool) (optional($marksheet ?? null)->landscape);
            $tpTwoUp = $tpLandscape && count($semester_items) > 1;


            // Sideways, the semesters run down two columns, in order, split
            // where the columns come out closest in height -- so a short
            // resit sits under its semester instead of beside a long one with
            // blank space below it. Each table is drawn into a buffer first
            // so its height can be counted before the columns are laid out.
            $tpSemTables = [];
        @endphp

        @if(!$tpTwoUp)
        <table class="tp-records-table">
            <thead>
                <tr>
                    <th class="tp-col-code tp-col-left">Code</th>
                    <th class="tp-col-title tp-col-left">Course Title</th>
                    <th class="tp-col-type">Type</th>
                    <th class="tp-col-cv">Credit</th>
                    <th class="tp-col-att">Attempted</th>
                    <th class="tp-col-ern">Earned</th>
                    <th class="tp-col-gpt">Grade Pt</th>
                    <th class="tp-col-grd">Grade</th>
                    <th class="tp-col-qpt">Quality Pts</th>
                </tr>
            </thead>
        @endif

            @foreach($semester_items as $semIdx => $semester_item)
            @if($tpTwoUp)@php ob_start(); @endphp<div class="tp-sem-cell"><table class="tp-records-table">@endif
            <tbody>
                {{-- Semester Header --}}
                <tr class="tp-sem-header">
                    {{-- Transferred credits carry no section of ours. --}}
                    <td colspan="9">{{ $semester_item[1] }} &mdash; {{ $semester_item[0] }}@if($semester_item[2] !== '') (Section: {{ $semester_item[2] }})@endif</td>
                </tr>
                {{-- Column Headers --}}
                <tr class="tp-col-headers">
                    <th class="tp-col-code tp-col-left">Code</th>
                    <th class="tp-col-title tp-col-left">Course Title</th>
                    <th class="tp-col-type">Type</th>
                    <th class="tp-col-cv">Credit</th>
                    <th class="tp-col-att">Attempted</th>
                    <th class="tp-col-ern">Earned</th>
                    <th class="tp-col-gpt">Grade Pt</th>
                    <th class="tp-col-grd">Grade</th>
                    <th class="tp-col-qpt">Quality Pts</th>
                </tr>

                @php
                    $sem_credits = 0;
                    $sem_qp = 0;
                    $sem_earned = 0;
                @endphp

                @foreach($row->studentEnrolls as $item)
                @if(isset($item->semester) && isset($item->session) && $semester_item[1] == $item->semester->title && $semester_item[0] == $item->session->title && $item->program_id == $selectedProgramId && $item->matricule == $currentEnroll->matricule)
                @foreach($item->subjects as $subject)
                {{-- This resit was passed and now shows in the semester the
                     course was first taken, so it is not listed twice. --}}
                @continue($resitOverride->isHidden($item->id, $subject->id))
                @php
                    $creditsAttempted = (float) $subject->credit_hour;
                    $sem_credits += $creditsAttempted;
                    $subject_grade = null;
                    $subjectGradePoint = null;
                    $subjectQualityPoints = null;
                    $creditsEarned = 0;

                    $typeLabel = $subject->subject_type == 1 ? 'C' : ($subject->subject_type == 2 ? 'UR' : 'E');

                    if (isset($item->subjectMarks)) {
                        foreach ($item->subjectMarks as $mark) {
                            if ($mark->subject_id == $subject->id) {
                                // The passed resit stands in for the original fail.
                                $mark = $resitOverride->replacementFor($item->id, $subject->id) ?? $mark;

                                if ($mark->is_visible_to_student) {
                                    $marks_per = round($mark->total_marks);
                                    foreach ($grades as $grade) {
                                        if ($marks_per >= $grade->min_mark && $marks_per <= $grade->max_mark) {
                                            $subjectGradePoint = (float) $grade->point;
                                            $subjectQualityPoints = $subjectGradePoint * $creditsAttempted;
                                            $sem_qp += $subjectQualityPoints;
                                            if ($subjectGradePoint > 0) {
                                                $sem_earned += $creditsAttempted;
                                                $creditsEarned = $creditsAttempted;
                                            }
                                            $subject_grade = $grade->title;
                                            break;
                                        }
                                    }
                                }
                                break;
                            }
                        }
                    }
                @endphp
                <tr>
                    <td class="tp-td-code">{{ $subject->code }}</td>
                    <td class="tp-td-title">{{ $subject->title }}</td>
                    <td class="tp-td-type">{{ $typeLabel }}</td>
                    <td>{{ number_format($creditsAttempted, 1) }}</td>
                    <td>{{ number_format($creditsAttempted, 1) }}</td>
                    <td>{{ !is_null($subjectGradePoint) ? number_format($creditsEarned, 1) : '—' }}</td>
                    <td>{{ !is_null($subjectGradePoint) ? number_format($subjectGradePoint, 2) : '—' }}</td>
                    <td class="tp-td-grade">{{ $subject_grade ?? '—' }}</td>
                    <td>{{ !is_null($subjectQualityPoints) ? number_format($subjectQualityPoints, 2) : '—' }}</td>
                </tr>
                @endforeach
                @endif
                @endforeach

                @php
                    $semGpa = $sem_credits > 0 ? $sem_qp / $sem_credits : 0;
                @endphp

                {{-- Semester subtotal --}}
                <tr class="tp-sem-subtotal">
                    <td class="tp-td-left" colspan="3"><strong>Semester Totals</strong></td>
                    <td><strong>{{ number_format($sem_credits, 1) }}</strong></td>
                    <td><strong>{{ number_format($sem_credits, 1) }}</strong></td>
                    <td><strong>{{ number_format($sem_earned, 1) }}</strong></td>
                    <td colspan="2"></td>
                    <td><strong>{{ number_format($sem_qp, 2) }}</strong></td>
                </tr>
                <tr class="tp-sem-gpa">
                    <td class="tp-td-left" colspan="4">Semester GPA: <span class="tp-sem-gpa-val">{{ number_format($semGpa, 2) }}</span></td>
                    <td colspan="5" style="text-align:right; font-size:8.5px; color:#555;">Credits Earned: {{ number_format($sem_earned, 1) }} / {{ number_format($sem_credits, 1) }}</td>
                </tr>
            </tbody>
            @if($tpTwoUp)</table></div>@php $tpSemTables[] = ob_get_clean(); @endphp@endif
            @endforeach

        @if($tpTwoUp)
        @php
            // Height of each table in rows, a long course title counting as
            // the two lines it wraps to at half the page's width.
            $tpWeights = array_map(function ($html) {
                preg_match_all('#<td class="tp-td-title">([^<]*)</td>#', $html, $m);
                $wrapped = count(array_filter($m[1], fn ($t) => mb_strlen(html_entity_decode(trim($t))) > 42));
                return substr_count($html, '<tr') + $wrapped;
            }, $tpSemTables);
            $tpSplit = 1;
            $tpBest = PHP_INT_MAX;
            for ($i = 1; $i < count($tpWeights); $i++) {
                $tall = max(array_sum(array_slice($tpWeights, 0, $i)), array_sum(array_slice($tpWeights, $i)));
                if ($tall < $tpBest) { $tpBest = $tall; $tpSplit = $i; }
            }
        @endphp
        <div class="tp-sem-cols">
            <div class="tp-sem-col">{!! implode('', array_slice($tpSemTables, 0, $tpSplit)) !!}</div>
            <div class="tp-sem-col">{!! implode('', array_slice($tpSemTables, $tpSplit)) !!}</div>
        </div>
        @else
        </table>
        @endif

        @if($tpLandscape)
        {{-- Sideways: the totals across the page, then one band with the key
             on the left and the verification and signature on the right,
             rather than a band for each. --}}
        @include('admin.marksheet.partials.totals', ['tpPart' => 'summary'])
        <div class="tp-bottom">
            <div class="tp-bottom-key">
                @include('admin.marksheet.partials.totals', ['tpPart' => 'key'])
            </div>
        @else
        @include('admin.marksheet.partials.totals')
        @endif

        {{-- The foot of the record: the verification at the left, the
             Registrar's signature at the right, on one band.

             The Registrar signs the transcript and nobody else does, so there
             is one rule and one caption. The three captioned rules that were
             here (left, centre, right -- the footer captions under Transcript
             -> Marksheet Setting, which are no longer read) took a band of
             their own above the verification, and that second band was what
             pushed a two-semester transcript's foot onto a second sheet.
             One signatory needs a third of the width, so the verification
             takes the rest beside it. --}}
        <div class="tp-footer-section">
            <div class="tp-foot">
                @if(!empty($transcriptRecord))
                <div class="tp-verify">
                    <div class="tp-verify-qr">
                        {{-- SVG, because the PNG back end needs the imagick extension
                             and this has to work on any server. --}}
                        {!! SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')
                                ->size(220)->margin(0)
                                ->errorCorrection('M')
                                ->generate($transcriptRecord->verification_url) !!}
                    </div>
                    <div class="tp-verify-text">
                        <strong>{{ __('Verify this transcript') }}</strong>
                        {{ __('Scan the code, or visit') }}
                        {{ $transcriptRecord->verification_url }}<br>
                        {{ __('Reference') }}:
                        <span class="tp-verify-code">{{ $transcriptRecord->verification_code }}</span>
                        &middot; {{ __('Issued') }}
                        {{ $transcriptRecord->issued_at?->format('d/m/Y') }}
                    </div>
                </div>
                @else
                <div class="tp-verify"></div>
                @endif
                <div class="tp-signatures">
                    <div class="tp-sig-block">
                        <div class="tp-sig-line"></div>
                        <div class="tp-sig-label">{{ __('Registrar') }}</div>
                    </div>
                </div>
            </div>
        </div>
        @if($tpLandscape)
        </div>{{-- end .tp-bottom --}}
        @endif

        {{-- End marker --}}
        <div class="tp-end-marker">End of Transcript</div>

    </div>{{-- end .tp-content --}}

                </td>
            </tr>
        </tbody>
    </table>{{-- end .tp-sheet --}}
</div>{{-- end .tp-page --}}
