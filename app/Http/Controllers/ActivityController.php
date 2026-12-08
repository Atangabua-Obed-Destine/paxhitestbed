<?php

namespace App\Http\Controllers;

use App\Services\Activity\Activity;
use App\Services\Activity\AskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The activity bubble's two calls, once per portal: its list (polled) and
 * "Ask". The portal comes from the route, the person from that portal's own
 * guard — never from anything the page sends.
 */
class ActivityController extends Controller
{
    protected const GUARDS = ['staff' => 'web', 'student' => 'student', 'applicant' => 'applicant'];

    public function staff() { return $this->list('staff'); }
    public function student() { return $this->list('student'); }
    public function applicant() { return $this->list('applicant'); }

    public function staffAsk(Request $r) { return $this->ask($r, 'staff'); }
    public function studentAsk(Request $r) { return $this->ask($r, 'student'); }
    public function applicantAsk(Request $r) { return $this->ask($r, 'applicant'); }

    protected function list(string $portal)
    {
        $person = Auth::guard(self::GUARDS[$portal])->user();
        abort_unless($person, 401);

        return response()->json(['on' => true] + Activity::build($portal, $person, request()->boolean('fresh')))
            ->header('Cache-Control', 'no-store');
    }

    protected function ask(Request $request, string $portal)
    {
        $person = Auth::guard(self::GUARDS[$portal])->user();
        abort_unless($person, 401);
        $request->validate([
            'question' => 'required|string|max:600',
            'history' => 'nullable|array|max:3',
            'page' => 'nullable|string|max:200',
        ]);

        return response()->json(app(AskService::class)->ask($portal, $person, (string) $request->input('question'),
            (array) $request->input('history', []), (string) $request->input('page', '')));
    }
}
