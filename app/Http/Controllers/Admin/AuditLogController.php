<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Audit\ActionNames;
use App\Services\Audit\Catalogue;
use App\Services\Audit\Line;
use App\Services\Audit\Narrator;
use App\Services\Audit\Search;
use App\Services\Audit\Seal;
use App\Services\LetterheadService;
use App\User;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The audit trail: what everybody did, with what it changed.
 *
 * One entry is one action of one person (App\Services\Audit\Recorder writes
 * them); the changes it made are under it.
 */
class AuditLogController extends Controller
{
    private const ON_PAPER = 1000;

    public function __construct()
    {
        $this->middleware('permission:audit-log-view', ['only' => ['index', 'show', 'check']]);
        $this->middleware('permission:audit-log-export', ['only' => ['export', 'print']]);
    }

    public function index(Request $request, Seal $seal)
    {
        // "Who is this about?" typed as a name or a number.
        $asked = is_string($request->input('person')) ? trim($request->input('person')) : '';
        $people = $asked !== '' ? Search::people($asked) : collect();
        if ($people->count() === 1) {
            return redirect()->route('admin.audit-log.index', ['about' => $people[0]['key'], 'period' => 'all'] + $request->except(['person', 'page', 'about', 'period']));
        }

        $search = new Search($request);
        $rows = $search->actions()->paginate(25)->appends($search->link());
        [$changes, $rest] = $search->changesOf($rows->getCollection());
        $narrator = new Narrator();
        $narrator->prepare($rows->getCollection()->concat($changes->flatten(1)));

        return view('admin.audit-log.index', [
            'title' => __('Audit trail'), 'search' => $search, 'rows' => $rows, 'changes' => $changes, 'rest' => $rest, 'say' => $narrator,
            'warnings' => $search->warnings(), 'asked' => $asked, 'people' => $people, 'seal' => $seal->state(),
            'staff' => User::orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'staff_id', 'status']),
            'aboutName' => $search->about ? $this->nameOf($narrator, $search->about) : null,
            'whoName' => $search->who && str_contains($search->who, ':') && !str_starts_with($search->who, 'staff:') ? $this->nameOf($narrator, explode(':', $search->who)) : null,
            'recordName' => $search->record ? trim(ucfirst(__(Catalogue::label($search->record[0]))) . ': ' . ($narrator->names()->of(...$search->record) ?? __('number :n', ['n' => $search->record[1]])), ': ') : null,
        ]);
    }

    /** One action, with everything it changed. */
    public function show($id)
    {
        $line = AuditLog::findOrFail($id);
        if (!$line->lead && $line->action_id && AuditLog::whereKey($line->action_id)->exists()) {
            return redirect()->to(route('admin.audit-log.show', $line->action_id) . '#line-' . $line->id);
        }

        $most = 300;
        $changes = AuditLog::where('action_id', $line->id)->orderBy('routine')->orderBy('id')->limit($most + 1)->get();
        $more = $changes->count() > $most;
        $changes = $changes->take($most);
        if (!in_array($line->event, ['action', 'downloaded', 'refused'], true)) {
            $changes->prepend($line); // an older line is the action and its first change in one
        }
        $narrator = new Narrator();
        $narrator->prepare($changes->concat([$line]));

        // back to the list as it was filtered, not to an empty one
        $list = route('admin.audit-log.index');
        $back = str_starts_with(url()->previous(), $list . '?') ? url()->previous() : $list;

        return view('admin.audit-log.show', ['title' => __('Audit trail'), 'back' => $back, 'row' => $line, 'changes' => $changes, 'more' => $more, 'say' => $narrator]);
    }

    /** The same list on paper, with the school's letterhead. */
    public function print(Request $request)
    {
        $search = new Search($request);
        $rows = $search->actions()->limit(self::ON_PAPER + 1)->get();
        $cut = $rows->count() > self::ON_PAPER;
        $rows = $rows->take(self::ON_PAPER);

        $narrator = new Narrator();
        $changes = collect();
        $rest = collect();
        foreach ($rows->chunk(200) as $some) {
            [$c, $r] = $search->changesOf($some);
            $narrator->prepare($some->concat($c->flatten(1)));
            $changes = $changes->union($c);
            $rest = $rest->union($r);
        }

        return view('admin.audit-log.print', [
            'search' => $search, 'rows' => $rows, 'changes' => $changes, 'rest' => $rest, 'say' => $narrator, 'cut' => $cut, 'most' => self::ON_PAPER,
            'letterhead' => app(LetterheadService::class)->render(), 'filters' => $this->inWords($search, $narrator),
        ]);
    }

    /** Every change on a line of its own, for a spreadsheet. */
    public function export(Request $request)
    {
        $search = new Search($request);
        $name = 'audit_trail_' . now()->format('Y-m-d_Hi') . '.csv';

        return response()->streamDownload(function () use ($search) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so that Excel reads the accents
            fputcsv($out, ['Line', 'Date', 'Time', 'Who', 'Kind of person', 'Signed in as', 'What was done', 'Change', 'Which record', 'Before and after', 'Result', 'What the system answered', 'Worth a look', 'Internet address', 'Device', 'Page']);

            set_time_limit(0); // a whole year takes minutes, and a file cut short does not say so
            $below = $say = null;
            $round = 0;
            do {
                $q = $search->actions()->reorder('id', 'desc')->limit(300);
                $rows = Line::get($below ? $q->where('id', '<', $below) : $q);
                if ($rows->isEmpty()) {
                    break;
                }
                $below = $rows->last()->id;
                $changes = Line::get(AuditLog::whereIn('action_id', $rows->pluck('id'))->when(!$search->everything, fn ($w) => $w->where('routine', false))->orderBy('id')->limit(30000))->groupBy('action_id');
                if (++$round % 20 === 1) {
                    $say = new Narrator(); // names already looked up would fill the memory
                }
                $say->prepare($rows->concat($changes->flatten(1)));

                foreach ($rows as $row) {
                    $under = collect($changes->get($row->id) ?? []);
                    if (!in_array($row->event, ['action', 'downloaded', 'refused'], true) || $under->isEmpty()) {
                        $under->prepend($row);
                    }
                    $who = $say->who($row);
                    $headline = $say->headline($row);
                    foreach ($under as $c) {
                        $itself = $c->id === $row->id && in_array($row->event, ['action', 'downloaded', 'refused'], true);
                        fputcsv($out, array_map([$this, 'cell'], [
                            $c->id, substr($c->created_at, 0, 10), substr($c->created_at, 11, 8), $who['name'], $who['kind'], $who['as'], $headline,
                            $itself ? '' : $say->what($c), $c->subject, $itself ? '' : $say->brief($c, 60), $this->outcome($row->outcome), $row->note,
                            implode('; ', array_map(fn ($f) => __(Catalogue::FLAGS[$f] ?? $f), array_filter(explode(',', (string) $c->flags)))),
                            $row->ip_address, Narrator::device($row->user_agent), $row->url,
                        ]));
                    }
                }
                flush();
            } while (true);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Reads every sealed day again, now. */
    public function check(Seal $seal)
    {
        set_time_limit(300);
        $wrong = $seal->check();
        $wrong
            ? Flasher::addError(trans_choice('{1} One day no longer agrees with its seal.|[2,*] :count days no longer agree with their seal.', $wrong, ['count' => $wrong]), __('msg_error'))
            : Flasher::addSuccess(__('Every sealed day was read again: no line has been changed, removed or added.'), __('msg_success'));

        return redirect()->route('admin.audit-log.index');
    }

    private function outcome(?string $outcome): string
    {
        return ['stopped' => __('Not done'), 'refused' => __('Refused'), 'failed' => __('Stopped by an error'), 'unfinished' => __('Not finished')][$outcome] ?? __('Done');
    }

    /** A cell that begins like a formula would be worked out by the spreadsheet. */
    private function cell($value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($value) ? "'" . $value : $value;
    }

    private function nameOf(Narrator $narrator, array $person): string
    {
        return $narrator->names()->of(['student' => 'students', 'staff' => 'users', 'application' => 'applications', 'applicant' => 'applicants'][$person[0]], $person[1]) ?? __('number :n', ['n' => $person[1]]);
    }

    private function inWords(Search $s, Narrator $narrator): Collection
    {
        return collect([
            $s->from || $s->to ? __('from :a to :b', ['a' => $s->from?->format('d M Y') ?? __('the beginning'), 'b' => $s->to ? $s->to->copy()->subDay()->format('d M Y') : now()->format('d M Y')]) : __('from the beginning to :b', ['b' => now()->format('d M Y')]),
            $s->who ? __('done by :who', ['who' => isset(Search::WHO[$s->who]) ? __(Search::WHO[$s->who]) : $this->nameOf($narrator, explode(':', $s->who))]) : null,
            $s->about ? __('about :who', ['who' => $this->nameOf($narrator, $s->about)]) : null,
            $s->record ? __('about :what', ['what' => __(Catalogue::label($s->record[0])) . ' ' . ($narrator->names()->of(...$s->record) ?? $s->record[1])]) : null,
            $s->area ? __(Catalogue::AREAS[$s->area]) : null,
            $s->kind ? __(Catalogue::KINDS[$s->kind]) : null,
            $s->flag ? ($s->flag === 'any' ? __('Worth a look') : __(Catalogue::FLAGS[$s->flag])) : null,
            $s->night ? __('between 22:00 and 05:00') : null,
            $s->text ? __('containing “:text”', ['text' => $s->text]) : null,
            $s->everything ? __('everything, also what the system does all the time') : null,
        ])->filter()->values();
    }
}
