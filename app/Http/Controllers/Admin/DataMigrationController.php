<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MigrationActivation;
use App\Models\MigrationBatch;
use App\Models\Student;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;
use App\Services\Migration\BatchWithdrawal;
use App\Services\Migration\GraduationsImporter;
use App\Services\Migration\LoginActivation;
use App\Services\Migration\MarkSheetImporter;
use App\Services\Migration\MarkSheetTemplate;
use App\Services\Migration\Reconciliation;
use App\Services\Migration\ReconciliationWorkbook;
use App\Services\Migration\RecordedYears;
use App\Services\Migration\StudentsImporter;
use App\Services\Migration\StudentsTemplate;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Admission > Data migration: bringing a school's existing students in.
 *
 * Phase 1 of the migration plan: recorded past years, the Students template,
 * upload with a preview, import, and withdrawing an upload. Mark sheets,
 * graduations and opening balances follow in later phases.
 *
 * Uploaded files are kept on the private disk (storage/app/migration), never
 * under public/: they hold names, birth dates and phone numbers.
 */
class DataMigrationController extends Controller
{
    private const DISK_DIR = 'migration/uploads';

    public function __construct()
    {
        $this->middleware('permission:data-migration-view', ['only' => ['index', 'template', 'batch', 'marksTemplate', 'graduationsTemplate']]);
        $this->middleware('permission:data-migration-import', ['only' => ['storeYear', 'upload', 'import', 'withdraw', 'marksUpload', 'marksImport', 'graduationsUpload', 'graduationsImport']]);
        $this->middleware('permission:data-migration-verify', ['only' => ['verify', 'reopen']]);
        $this->middleware('permission:data-migration-activate', ['only' => ['activatePreview', 'activate', 'activation', 'slips', 'reissue']]);
        $this->middleware('permission:data-migration-view', ['only' => ['reconciliation', 'reconciliationExport']]);
        $this->middleware('permission:data-migration-reconcile', ['only' => ['reconciliationCounts', 'reconciliationExplain', 'reconciliationSample', 'reconciliationSampleCheck', 'reconciliationSampleRemove', 'reconciliationSignOff']]);
    }

    public function index(RecordedYears $years)
    {
        return view('admin.data-migration.index', [
            'title' => __('Data migration'),
            'years' => $years->all(),
            'batches' => MigrationBatch::with(['creator', 'program', 'session', 'semester'])->orderByDesc('id')->limit(100)->get(),
            'activations' => \App\Models\MigrationActivation::with(['creator', 'batch'])->withCount([
                'studentsActivated as signed_in' => fn ($q) => $q->where('must_change_password', false),
            ])->orderByDesc('id')->limit(100)->get(),
            'programmes' => Program::where('status', 1)->orderBy('title')->get(),
            'semesters' => Semester::where('status', 1)->orderBy('year')->orderBy('semester_type')->orderBy('is_resit')->get(),
        ]);
    }

    public function storeYear(Request $request, RecordedYears $years)
    {
        $request->validate([
            'title' => 'required|string|max:191',
            'start_date' => 'required|date',
            'end_date' => 'required|date',
        ]);

        try {
            $session = $years->create($request->title, $request->start_date, $request->end_date);
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back()->withInput();
        }

        Flasher::addSuccess(__(':title is set up as a recorded year. It will never become the current year.', ['title' => $session->title]), __('msg_success'));

        return redirect()->route('admin.data-migration.index');
    }

    public function template(StudentsTemplate $template)
    {
        return response($template->bytes(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="students_template.xlsx"',
        ]);
    }

    /** Upload and check. Nothing is saved but the file; the preview says what would happen. */
    public function upload(Request $request, StudentsImporter $importer)
    {
        $request->validate([
            'file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt',
        ]);

        $file = $request->file('file');
        $token = (string) Str::uuid();
        $stored = $file->storeAs(self::DISK_DIR, $token . '.' . strtolower($file->getClientOriginalExtension()));

        try {
            $report = $importer->check(Storage::path($stored), $file->getClientOriginalName());
        } catch (\Throwable $e) {
            Storage::delete($stored);
            Flasher::addError(__('The file could not be read: :reason', ['reason' => $e->getMessage()]), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        session(['data_migration_upload.' . $token => ['path' => $stored, 'name' => $file->getClientOriginalName()]]);

        return view('admin.data-migration.preview', [
            'title' => __('Check before importing'),
            'report' => $report,
            'token' => $token,
            'fileName' => $file->getClientOriginalName(),
        ]);
    }

    public function import(Request $request, StudentsImporter $importer)
    {
        $request->validate(['token' => 'required|uuid', 'confirm' => 'accepted']);
        $upload = session('data_migration_upload.' . $request->token);
        if (!$upload || !Storage::exists($upload['path'])) {
            Flasher::addError(__('That upload has expired. Upload the file again.'), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        try {
            $batch = $importer->import(Storage::path($upload['path']), $upload['name'], $upload['path'], Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        session()->forget('data_migration_upload.' . $request->token);
        $s = $batch->summary;
        Flasher::addSuccess(__('Imported :created students (:active current, :graduated graduated, :left left); :skipped already here were skipped.', [
            'created' => $s['active'] + $s['graduated'] + $s['left'],
            'active' => $s['active'], 'graduated' => $s['graduated'], 'left' => $s['left'], 'skipped' => $s['skipped'],
        ]), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    public function batch(MigrationBatch $batch, BatchWithdrawal $withdrawal)
    {
        return view('admin.data-migration.batch', [
            'title' => __('Upload #:id', ['id' => $batch->id]),
            'batch' => $batch,
            'students' => $batch->students()->with(['program', 'currentEnroll.semester'])->orderBy('last_name')->limit(500)->get(),
            'sheet' => $batch->type === MigrationBatch::TYPE_MARKS
                ? \App\Models\StudentEnroll::with(['student', 'subjectMarks.subject'])->where('migration_batch_id', $batch->id)->get()
                : collect(),
            'graduations' => $batch->type === MigrationBatch::TYPE_GRADUATIONS
                ? \App\Models\StudentGraduation::with(['student', 'program'])->where('migration_batch_id', $batch->id)->get()
                : collect(),
            'blockers' => $withdrawal->blockers($batch),
            'activationOptions' => $batch->type === MigrationBatch::TYPE_STUDENTS && !$batch->isWithdrawn()
                ? app(LoginActivation::class)->options($batch)
                : null,
            'activations' => \App\Models\MigrationActivation::where('migration_batch_id', $batch->id)->orderByDesc('id')->get(),
        ]);
    }

    public function withdraw(Request $request, MigrationBatch $batch, BatchWithdrawal $withdrawal)
    {
        $request->validate(['reason' => 'required|string|max:500']);

        try {
            $withdrawal->withdraw($batch, $request->reason, Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back();
        }

        Flasher::addSuccess(__('Upload #:id was withdrawn: everything it created is gone.', ['id' => $batch->id]), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    /* ---------------- Mark sheets ---------------- */

    private function sheetFrom(Request $request): array
    {
        $request->validate([
            'program' => 'required|exists:programs,id',
            'session' => 'required|exists:sessions,id',
            'semester' => 'required|exists:semesters,id',
        ]);

        return [Program::findOrFail($request->program), Session::findOrFail($request->session), Semester::findOrFail($request->semester)];
    }

    public function marksTemplate(Request $request, MarkSheetTemplate $template)
    {
        [$program, $session, $semester] = $this->sheetFrom($request);
        $name = \Illuminate\Support\Str::slug($program->shortcode . ' ' . $session->title . ' ' . $semester->title, '_') . '.xlsx';

        return response($template->bytes($program, $session, $semester), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    public function marksUpload(Request $request, MarkSheetImporter $importer)
    {
        [$program, $session, $semester] = $this->sheetFrom($request);
        $request->validate(['out_of' => 'required|in:20,100', 'file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt']);

        $file = $request->file('file');
        $token = (string) Str::uuid();
        $stored = $file->storeAs(self::DISK_DIR, $token . '.' . strtolower($file->getClientOriginalExtension()));
        try {
            $report = $importer->check(Storage::path($stored), $file->getClientOriginalName(), $program, $session, $semester, (int) $request->out_of);
        } catch (\Throwable $e) {
            Storage::delete($stored);
            Flasher::addError(__('The file could not be read: :reason', ['reason' => $e->getMessage()]), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        session(['data_migration_upload.' . $token => [
            'path' => $stored, 'name' => $file->getClientOriginalName(),
            'program' => $program->id, 'session' => $session->id, 'semester' => $semester->id, 'out_of' => (int) $request->out_of,
        ]]);

        return view('admin.data-migration.marks-preview', [
            'title' => __('Check before importing'),
            'report' => $report, 'token' => $token, 'fileName' => $file->getClientOriginalName(),
            'program' => $program, 'session' => $session, 'semester' => $semester, 'outOf' => (int) $request->out_of,
        ]);
    }

    public function marksImport(Request $request, MarkSheetImporter $importer)
    {
        $request->validate(['token' => 'required|uuid', 'confirm' => 'accepted']);
        $upload = session('data_migration_upload.' . $request->token);
        if (!$upload || !isset($upload['program']) || !Storage::exists($upload['path'])) {
            Flasher::addError(__('That upload has expired. Upload the file again.'), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        try {
            $batch = $importer->import(Storage::path($upload['path']), $upload['name'], $upload['path'],
                Program::findOrFail($upload['program']), Session::findOrFail($upload['session']), Semester::findOrFail($upload['semester']),
                (int) $upload['out_of'], Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }

        session()->forget('data_migration_upload.' . $request->token);
        Flasher::addSuccess(__('Imported :results results for :students students. Students see them only after the Registrar verifies the sheet.', [
            'results' => $batch->summary['results'], 'students' => $batch->summary['students'],
        ]), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    public function verify(MigrationBatch $batch, MarkSheetImporter $importer)
    {
        try {
            $importer->verify($batch, (int) Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back();
        }
        Flasher::addSuccess(__('Verified. The results of this sheet are now on the students\' transcripts.'), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    public function reopen(Request $request, MigrationBatch $batch, MarkSheetImporter $importer)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        try {
            $importer->reopen($batch, $request->reason, (int) Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back();
        }
        Flasher::addSuccess(__('Reopened. Its results are hidden from students until the sheet is verified again.'), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    /* ---------------- Graduations ---------------- */

    public function graduationsTemplate(GraduationsImporter $importer)
    {
        return response($importer->templateBytes(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="graduations_template.xlsx"',
        ]);
    }

    public function graduationsUpload(Request $request, GraduationsImporter $importer)
    {
        $request->validate(['file' => 'required|file|max:10240|mimes:xlsx,xls,csv,txt']);
        $file = $request->file('file');
        $token = (string) Str::uuid();
        $stored = $file->storeAs(self::DISK_DIR, $token . '.' . strtolower($file->getClientOriginalExtension()));
        try {
            $report = $importer->check(Storage::path($stored), $file->getClientOriginalName());
        } catch (\Throwable $e) {
            Storage::delete($stored);
            Flasher::addError(__('The file could not be read: :reason', ['reason' => $e->getMessage()]), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }
        session(['data_migration_upload.' . $token => ['path' => $stored, 'name' => $file->getClientOriginalName(), 'kind' => 'graduations']]);

        return view('admin.data-migration.graduations-preview', [
            'title' => __('Check before importing'), 'report' => $report, 'token' => $token, 'fileName' => $file->getClientOriginalName(),
        ]);
    }

    public function graduationsImport(Request $request, GraduationsImporter $importer)
    {
        $request->validate(['token' => 'required|uuid', 'confirm' => 'accepted']);
        $upload = session('data_migration_upload.' . $request->token);
        if (!$upload || ($upload['kind'] ?? null) !== 'graduations' || !Storage::exists($upload['path'])) {
            Flasher::addError(__('That upload has expired. Upload the file again.'), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }
        try {
            $batch = $importer->import(Storage::path($upload['path']), $upload['name'], $upload['path'], Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.data-migration.index');
        }
        session()->forget('data_migration_upload.' . $request->token);
        Flasher::addSuccess(__('Imported :n graduations.', ['n' => $batch->summary['graduations']]), __('msg_success'));

        return redirect()->route('admin.data-migration.batch', $batch->id);
    }

    /* ---------------- Logins (go-live) ---------------- */

    private function activationFilters(Request $request): array
    {
        $request->validate([
            'status' => 'nullable|array',
            'status.*' => 'in:0,1,2',
            'program_id' => 'nullable|integer',
            'intake_id' => 'nullable|integer',
        ]);

        return $request->only(['status', 'program_id', 'intake_id']);
    }

    /** Who would get a login: shown before anything is switched on. */
    public function activatePreview(Request $request, MigrationBatch $batch, LoginActivation $activation)
    {
        abort_unless($batch->type === MigrationBatch::TYPE_STUDENTS && !$batch->isWithdrawn(), 404);
        $filters = $this->activationFilters($request);

        return view('admin.data-migration.activate-preview', [
            'title' => __('Switch logins on'),
            'batch' => $batch,
            'filters' => $filters,
            'group' => LoginActivation::describe($filters),
            'students' => $activation->candidates($batch, $filters)->load('program'),
        ]);
    }

    public function activate(Request $request, MigrationBatch $batch, LoginActivation $activation)
    {
        abort_unless($batch->type === MigrationBatch::TYPE_STUDENTS && !$batch->isWithdrawn(), 404);
        $filters = $this->activationFilters($request);
        $request->validate(['confirm' => 'accepted', 'expected' => 'required|integer|min:1']);

        // The preview's count must still hold: nobody activates a group
        // bigger than the one they looked at.
        $count = $activation->candidates($batch, $filters)->count();
        if ($count !== (int) $request->expected) {
            Flasher::addError(__('The group changed since you looked at it (:n now). Check the list again.', ['n' => $count]), __('msg_error'));

            return redirect()->route('admin.data-migration.activate.preview', ['batch' => $batch->id] + $filters);
        }

        try {
            $done = $activation->activate($batch, $filters, Auth::guard('web')->id(), $request->boolean('email'));
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.data-migration.batch', $batch->id);
        }

        Flasher::addSuccess(__(':n logins switched on. Print the slips and hand them out.', ['n' => $done->students]), __('msg_success'));

        return redirect()->route('admin.data-migration.activation', $done->id);
    }

    public function activation(MigrationActivation $activation)
    {
        return view('admin.data-migration.activation', [
            'title' => __('Logins switched on #:id', ['id' => $activation->id]),
            'activation' => $activation->load(['batch', 'creator']),
            'students' => $activation->studentsActivated()->with('program')->orderBy('last_name')->orderBy('first_name')->get(),
        ]);
    }

    /** Printable slips: all of the group still waiting to sign in, or one student. */
    public function slips(Request $request, MigrationActivation $activation)
    {
        $students = $activation->studentsActivated()->with('program')
            ->when($request->filled('student'), fn ($q) => $q->where('id', (int) $request->student))
            ->where('must_change_password', true)
            ->orderBy('last_name')->orderBy('first_name')->get();

        return view('admin.data-migration.slips', [
            'title' => __('Login slips'),
            'activation' => $activation,
            'students' => $students,
        ]);
    }

    public function reissue(MigrationActivation $activation, Student $student, LoginActivation $service)
    {
        try {
            $service->reissue($activation, $student, Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back();
        }

        Flasher::addSuccess(__('New temporary password for :name. Print the slip: the old one no longer works.', ['name' => trim($student->first_name . ' ' . $student->last_name)]), __('msg_success'));

        return redirect()->route('admin.data-migration.activation', ['activation' => $activation->id, 'printed' => $student->id]);
    }

    /* ======================= Phase 4: reconciliation ======================= */

    /** The reconciliation report: the sign-off gate before go-live. */
    public function reconciliation(Reconciliation $reconciliation)
    {
        return view('admin.data-migration.reconciliation', [
            'title' => __('Reconciliation'),
            'r' => $reconciliation->report(),
            'tolerance' => Reconciliation::TOLERANCE,
            'sampleSize' => Reconciliation::SAMPLE_SIZE,
        ]);
    }

    public function reconciliationExport(Reconciliation $reconciliation, ReconciliationWorkbook $workbook)
    {
        $path = $workbook->write($reconciliation->report());

        return response()->download($path, 'migration-reconciliation-' . now()->format('Y-m-d') . '.xlsx')->deleteFileAfterSend(true);
    }

    public function reconciliationCounts(Request $request, Reconciliation $reconciliation)
    {
        $request->validate(['expected' => 'array']);

        return $this->reconciled(fn () => __(':n figure(s) saved.', ['n' => $reconciliation->saveExpected((array) $request->input('expected', []), Auth::guard('web')->id())]), '#counts');
    }

    public function reconciliationExplain(Request $request, Reconciliation $reconciliation)
    {
        $request->validate(['kind' => 'required|string', 'key' => 'required|string|max:191', 'note' => 'nullable|string|max:2000']);

        return $this->reconciled(function () use ($request, $reconciliation) {
            $reconciliation->explain($request->kind, $request->key, $request->note, Auth::guard('web')->id());

            return trim((string) $request->note) === '' ? __('Explanation withdrawn.') : __('Explanation saved.');
        }, '#' . $request->kind);
    }

    public function reconciliationSample(Request $request, Reconciliation $reconciliation)
    {
        $request->validate(['matricule' => 'required|string|max:191']);

        return $this->reconciled(fn () => __(':name added to the sample. Open the transcript, compare it with the old one, then record the outcome.', [
            'name' => trim($reconciliation->addToSample($request->matricule, Auth::guard('web')->id())->first_name),
        ]), '#sample');
    }

    public function reconciliationSampleCheck(Request $request, Student $student, Reconciliation $reconciliation)
    {
        $request->validate(['outcome' => 'required|in:matches,differs', 'note' => 'nullable|string|max:2000']);

        return $this->reconciled(function () use ($request, $student, $reconciliation) {
            $reconciliation->markSample($student->id, $request->outcome, $request->note, Auth::guard('web')->id());

            return $request->outcome === 'matches' ? __('Recorded: the transcript matches.') : __('Recorded: the transcript differs.');
        }, '#sample');
    }

    public function reconciliationSampleRemove(Student $student, Reconciliation $reconciliation)
    {
        $reconciliation->removeFromSample($student->id);

        return redirect()->to(route('admin.data-migration.reconciliation') . '#sample');
    }

    public function reconciliationSignOff(Request $request, Reconciliation $reconciliation)
    {
        $request->validate(['confirm' => 'accepted', 'note' => 'nullable|string|max:2000']);

        return $this->reconciled(function () use ($request, $reconciliation) {
            $reconciliation->signOff(Auth::guard('web')->id(), $request->note);

            return __('Signed off. The figures approved are kept with your name and the time.');
        }, '#signoff');
    }

    /** Run a reconciliation action and come back to the report with its outcome. */
    private function reconciled(callable $action, string $anchor = '')
    {
        try {
            Flasher::addSuccess($action(), __('msg_success'));
        } catch (\RuntimeException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));
        }

        return redirect()->to(route('admin.data-migration.reconciliation') . $anchor);
    }
}
