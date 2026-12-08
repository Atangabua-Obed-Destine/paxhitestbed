<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivitySetting;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Settings of the activity bubble's "Ask": on or off per portal, and questions per person per day. */
class ActivitySettingController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:activity-setting-view')->only('index');
        $this->middleware('permission:activity-setting-edit')->only('update');
    }

    public function index()
    {
        $since = today();
        $usage = DB::table('ask_questions')->where('created_at', '>=', $since)
            ->selectRaw('portal, count(*) as asked, sum(answered) as answered, count(distinct person_id) as people')
            ->groupBy('portal')->get()->keyBy('portal');

        return view('admin.activity-setting.index', [
            'title' => __('Activity bubble'),
            'row' => ActivitySetting::current(),
            'usage' => $usage,
            'keySet' => (bool) config('services.gemini.api_key'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'limit_staff' => 'required|integer|min:1|max:500',
            'limit_student' => 'required|integer|min:1|max:500',
            'limit_applicant' => 'required|integer|min:1|max:500',
        ]);
        foreach (['ask_staff', 'ask_student', 'ask_applicant'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        $data['updated_by'] = Auth::id();
        ActivitySetting::current()->update($data);

        Flasher::addSuccess(__('Saved.'), __('msg_success'));

        return redirect()->route('admin.activity-setting.index');
    }
}
