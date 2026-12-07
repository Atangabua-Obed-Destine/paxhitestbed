<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MigrationBatch;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;
use App\Services\Migration\BatchWithdrawal;
use App\Services\Migration\GraduationsImporter;
use App\Services\Migration\MarkSheetImporter;
use App\Services\Migration\MarkSheetTemplate;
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
    }

    public function index(RecordedYears $years)
    {
        return view('admin.data-migration.index', [
            'title' => __('Data migration'),
            'years' => $years->all(),
            'batches' => MigrationBatch::with(['creator', 'program', 'session', 'semester'])->orderByDesc('id')->limit(100)->get(),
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
}
