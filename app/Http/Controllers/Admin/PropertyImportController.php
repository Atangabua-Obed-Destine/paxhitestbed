<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\PropertyImport;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** The school's own list from Excel: checked and shown first, added only on a second yes. */
class PropertyImportController extends Controller
{
    public function __construct(protected PropertyImport $import)
    {
        $this->middleware('permission:equipment-manage');
    }

    public function form()
    {
        return view('admin.equipment.import', ['title' => __('Bring in an Excel list'), 'columns' => PropertyImport::columns(), 'read' => null, 'token' => null]);
    }

    public function template()
    {
        return response()->streamDownload(fn () => IOFactory::createWriter($this->import->template(), 'Xlsx')->save('php://output'),
            'property-list.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function check(Request $request)
    {
        $request->validate(['file' => 'required|file|max:5120|mimes:xlsx,xls,csv,txt'], [
            'file.required' => __('Choose the file first.'),
            'file.mimes' => __('Choose an Excel file (.xlsx).'),
            'file.max' => __('The file is larger than 5 MB.'),
        ]);
        $token = Str::random(40);
        $folder = $this->folder();
        // Files looked at and never confirmed do not pile up.
        foreach (File::files($folder) as $old) {
            if ($old->getMTime() < now()->subDay()->getTimestamp()) {
                File::delete($old->getPathname());
            }
        }
        $ext = in_array($e = strtolower($request->file('file')->getClientOriginalExtension()), ['xlsx', 'xls', 'csv'], true) ? $e : 'csv';
        $request->file('file')->move($folder, $this->name($token, $ext));
        $read = $this->import->read($folder . '/' . $this->name($token, $ext));
        if ($read['problems']) {
            File::delete($folder . '/' . $this->name($token, $ext));
            $token = null;
        }

        return view('admin.equipment.import', ['title' => __('Bring in an Excel list'), 'columns' => PropertyImport::columns(), 'read' => $read, 'token' => $token]);
    }

    public function save(Request $request)
    {
        $token = (string) $request->input('token');
        $file = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? collect(['xlsx', 'xls', 'csv'])
            ->map(fn ($e) => $this->folder() . '/' . $this->name($token, $e))->first(fn ($f) => is_file($f)) : null;
        // Taking the file away first means a double click cannot add everything twice.
        $claimed = $file ? preg_replace('/\.(\w+)$/', '.taken.$1', $file) : null;
        if (!$file || !@rename($file, $claimed)) {
            Flasher::addError(__('This list was already added, or was checked too long ago. Look at the property list before choosing the file again.'), __('msg_error'));

            return redirect()->route('admin.equipment.import');
        }
        try {
            $ids = $this->import->save($this->import->read($claimed), Auth::guard('web')->id());
        } catch (DeskRefusal $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.equipment.import');
        } catch (\Throwable $e) {
            Log::error('Property import failed', ['error' => $e->getMessage()]);
            Flasher::addError(__('Something went wrong and nothing was added. Try again, or ask for help.'), __('msg_error'));

            return redirect()->route('admin.equipment.import');
        } finally {
            File::delete($claimed);
        }
        Flasher::addSuccess(trans_choice(':count item added. Now print the sticker.|:count items added. Now print their stickers.', count($ids), ['count' => count($ids)]), __('msg_success'));

        return redirect()->route('admin.equipment.items.index', ['added' => min($ids) . '-' . max($ids)]);
    }

    protected function folder(): string
    {
        $folder = storage_path('app/property-lists');
        // Quiet when two people make it at the same moment.
        File::isDirectory($folder) || File::makeDirectory($folder, 0755, true, true);

        return $folder;
    }

    protected function name(string $token, string $ext): string
    {
        return Auth::guard('web')->id() . '-' . $token . '.' . $ext;
    }
}
