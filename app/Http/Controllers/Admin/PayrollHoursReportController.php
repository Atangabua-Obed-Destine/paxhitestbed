<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HourlyRate;
use App\Models\PayrollHourLine;
use App\Models\Program;
use App\Models\Subject;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * The hours paid through payroll: per staff member, course and month, with
 * the rate and where it came from. For checking claim forms against the
 * timetable, and for what each course costs in part-time teaching.
 */
class PayrollHoursReportController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:payroll-report');
    }

    public function index(Request $request)
    {
        $request->validate([
            'from' => 'nullable|date_format:Y-m',
            'to' => 'nullable|date_format:Y-m',
            'staff' => 'nullable|integer',
            'program' => 'nullable|integer',
            'subject' => 'nullable|integer',
            'status' => 'nullable|in:all,paid,unpaid',
        ]);

        $from = Carbon::parse(($request->from ?: now()->subMonths(2)->format('Y-m')) . '-01')->startOfMonth();
        $to = Carbon::parse(($request->to ?: now()->format('Y-m')) . '-01')->startOfMonth();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        $status = $request->status ?: 'all';

        $lines = PayrollHourLine::with(['payroll.user', 'subject', 'program'])
            ->whereHas('payroll', function ($q) use ($from, $to, $status, $request) {
                $q->whereBetween('salary_month', [$from->toDateString(), $to->toDateString()]);
                if ($status === 'paid') {
                    $q->where('status', 1);
                } elseif ($status === 'unpaid') {
                    $q->where('status', 0);
                }
                if ($request->staff) {
                    $q->where('user_id', $request->staff);
                }
            })
            ->when($request->program, fn ($q) => $q->where('program_id', $request->program))
            ->when($request->subject, fn ($q) => $q->where('subject_id', $request->subject))
            ->get()
            ->sortBy(fn ($l) => [$l->payroll->salary_month, $l->payroll->user->first_name ?? '', $l->payroll->user->last_name ?? '', $l->sort])
            ->values();

        if ($request->export === 'csv') {
            return $this->csv($lines, $from, $to);
        }

        $byStaff = $lines->groupBy(fn ($l) => $l->payroll->user_id)->map(fn ($g) => [
            'user' => $g->first()->payroll->user,
            'hours' => $g->filter(fn ($l) => $l->unit() === 'hour')->sum('quantity'),
            'amount' => $g->sum('amount'),
            'lines' => $g->count(),
            'typed' => $g->where('rate_source', 'typed')->count(),
        ])->sortByDesc('amount')->values();

        $byCourse = $lines->groupBy(fn ($l) => ($l->subject_id ?: 0) . '|' . ($l->program_id ?: 0))->map(fn ($g) => [
            'subject' => $g->first()->subject,
            'program' => $g->first()->program,
            'hours' => $g->filter(fn ($l) => $l->unit() === 'hour')->sum('quantity'),
            'amount' => $g->sum('amount'),
            'staff' => $g->pluck('payroll.user_id')->unique()->count(),
        ])->sortByDesc('amount')->values();

        return view('admin.payroll-hours-report.index', [
            'title' => __('Hours paid'),
            'lines' => $lines,
            'byStaff' => $byStaff,
            'byCourse' => $byCourse,
            'from' => $from,
            'to' => $to,
            'status' => $status,
            'staff' => User::where('status', 1)->orderBy('first_name')->get(['id', 'staff_id', 'first_name', 'last_name', 'salary_type']),
            'programs' => Program::orderBy('title')->get(['id', 'title', 'shortcode']),
            'subjects' => Subject::orderBy('code')->get(['id', 'code', 'title']),
            'sources' => PayrollHourLine::SOURCES,
        ]);
    }

    private function csv($lines, Carbon $from, Carbon $to)
    {
        $name = 'hours-paid-' . $from->format('Y-m') . '-to-' . $to->format('Y-m') . '.csv';

        return response()->streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Month', 'Staff ID', 'Staff member', 'Activity', 'Course code', 'Course', 'Programme', 'Quantity', 'Unit', 'Rate', 'Amount', 'Rate from', 'Rate card rate', 'Note', 'Claim form', 'Payroll status']);
            foreach ($lines as $l) {
                $p = $l->payroll;
                fputcsv($out, [
                    Carbon::parse($p->salary_month)->format('Y-m'),
                    $p->user->staff_id ?? '',
                    trim(($p->user->first_name ?? '') . ' ' . ($p->user->last_name ?? '')),
                    HourlyRate::activityLabel($l->activity),
                    $l->subject->code ?? '',
                    $l->subject->title ?? '',
                    $l->program ? ($l->program->shortcode ?: $l->program->title) : '',
                    $l->quantity,
                    HourlyRate::UNITS[$l->unit()]['many'],
                    $l->rate,
                    $l->amount,
                    PayrollHourLine::SOURCES[$l->rate_source] ?? $l->rate_source,
                    $l->card_rate,
                    $l->note,
                    $p->claim_reference,
                    $p->status == 1 ? 'Paid' : 'Not paid',
                ]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
