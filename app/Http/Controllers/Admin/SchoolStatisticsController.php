<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ReportSheet;
use App\Exports\SchoolStatisticsExport;
use App\Http\Controllers\Controller;
use App\Services\LetterheadService;
use App\Services\SchoolStatistics;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * How many students and staff the school has: by sex, programme, age, region...
 *
 * Whoever may open the student list sees the students, whoever may open the
 * staff list sees the staff: it shows nothing those lists do not.
 */
class SchoolStatisticsController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:student-view|user-view');
    }

    public function index(Request $request)
    {
        return view('admin.statistics.index', $this->figures($request) + ['title' => __('School statistics')]);
    }

    public function pdf(Request $request)
    {
        $letterhead = app(LetterheadService::class);

        return Pdf::loadView('admin.statistics.pdf', $this->figures($request) + [
            'letterhead' => $letterhead->render(true),
            'letterheadStyles' => $letterhead->styles(),
            'institution' => $letterhead->institutionName(),
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', true)
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isFontSubsettingEnabled', true)
            ->stream($this->filename() . '.pdf');
    }

    public function excel(Request $request)
    {
        return Excel::download(new SchoolStatisticsExport($this->figures($request), app(LetterheadService::class)->institutionName()), $this->filename() . '.xlsx');
    }

    /** The people behind one figure, on a page or as an Excel file. */
    public function people(Request $request)
    {
        $of = $request->query('of') === 'staff' ? 'staff' : 'students';
        abort_unless(Auth::user()->can($of === 'staff' ? 'user-view' : 'student-view'), 403);

        $stats = new SchoolStatistics($request->query());
        $word = fn ($k) => is_string($request->query($k)) && $request->query($k) !== '' ? $request->query($k) : null;
        $behind = $stats->behind($of, $word('by'), $word('is'), $word('sex'));
        abort_if($behind === null, 404);

        $data = $behind + ['of' => $of, 'stats' => $stats, 'by' => $word('by'), 'is' => $word('is'), 'sex' => $word('sex')];
        $data['columns'] = $this->columns($data);

        if ($request->boolean('excel')) {
            $rows = $data['rows']->map(fn ($r) => array_map(fn ($value) => $value($r), array_values($data['columns'])))->all();
            $about = ($of === 'staff' ? __('Staff as they are today') : $stats->scope()) . '. ' . now()->format('d M Y H:i');

            return Excel::download(
                new ReportSheet(__('Names'), [app(LetterheadService::class)->institutionName(), $data['title'], $about], array_keys($data['columns']), $rows, [], [0]),
                Str::limit(Str::slug($data['title']), 80, '') . '-' . now()->format('Y-m-d') . '.xlsx'
            );
        }

        return view('admin.statistics.people', $data);
    }

    private function figures(Request $request): array
    {
        $stats = new SchoolStatistics($request->query());
        $students = Auth::user()->can('student-view');
        $staff = Auth::user()->can('user-view');

        return [
            'stats' => $stats,
            'students' => $students ? SchoolStatistics::count($stats->students()) : null,
            'studentTables' => $students ? $stats->studentTables() : [],
            'years' => $students ? $stats->overTheYears() : collect(),
            'checks' => $students
                ? collect(SchoolStatistics::CHECKS)->map(fn ($label, $k) => ['label' => __($label), 'count' => $stats->check($k)->count()])->filter(fn ($c) => $c['count'] > 0)
                : collect(),
            'staff' => $staff ? SchoolStatistics::count($stats->staff()) : null,
            'staffTables' => $staff ? $stats->staffTables() : [],
        ];
    }

    /** heading => what to put under it */
    private function columns(array $data): array
    {
        $name = [__('Name') => fn ($r) => $r->name, __('Sex') => fn ($r) => SchoolStatistics::sexName($r->sex)];

        if ($data['of'] === 'staff') {
            $columns = [__('Staff ID') => fn ($r) => $r->code] + $name + [
                __('Department') => fn ($r) => $r->department[1],
                __('Position') => fn ($r) => $r->designation[1],
                __('Contract') => fn ($r) => $r->contract[1],
                __('Age') => fn ($r) => $r->agenow ?? '',
            ];
        } else {
            $columns = [__('Matricule') => fn ($r) => $r->code] + $name + [
                __('Programme') => fn ($r) => $r->programme[1],
                __('Year of study') => fn ($r) => $r->level[1],
                __('Age') => fn ($r) => $r->agenow ?? '',
                __('Religion') => fn ($r) => $r->religion[1],
                __('Region where they live') => fn ($r) => $r->region[1],
            ];
        }

        // Where a record has to be put right, what it says now.
        if (($data['by'] === 'check' && $data['is'] === 'dob') || ($data['by'] === 'age' && $data['is'] === 'none')) {
            $columns[__('Date of birth on record')] = fn ($r) => $r->dob ? Carbon::parse($r->dob)->format('d M Y') : __('None');
        } elseif ($data['by'] === 'region' || ($data['by'] === 'check' && $data['is'] === 'region')) {
            $columns[__('Region as typed')] = fn ($r) => $r->typed_region ?: __('Nothing');
        } elseif ($data['by'] === 'home') {
            $columns[__('Permanent region as typed')] = fn ($r) => $r->typed_home ?: __('Nothing');
        }

        return $columns;
    }

    private function filename(): string
    {
        return 'school-statistics-' . now()->format('Y-m-d');
    }
}
