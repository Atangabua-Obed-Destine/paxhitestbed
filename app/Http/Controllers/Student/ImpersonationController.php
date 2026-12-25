<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Support\PortalHandoff;
use App\User;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The student-address end of "Login as student" when the portals have their
 * own addresses (see App\Support\PortalHandoff).
 */
class ImpersonationController extends Controller
{
    public function enter(Request $request, string $token)
    {
        $grant = PortalHandoff::consume($token);
        $admin = $grant ? User::find($grant['admin']) : null;

        // Checked again here, at the moment of use: the pass proves where the
        // request came from, not that the admin may still do this.
        if (!$grant || !$admin || (string) $admin->status !== '1' || !$admin->can('student-edit')) {
            Flasher::addError(__('That link to sign in as a student has expired or was already used. Start again from the student list.'), __('msg_error'));

            return redirect()->route('student.login');
        }

        $request->session()->regenerate();
        Auth::guard('student')->loginUsingId($grant['student']);
        $request->session()->put('impersonate_admin_id', $admin->id);
        app(\App\Services\Audit\Recorder::class)->say('impersonated', Auth::guard('student')->user(), __('A member of staff signed in as this student'), null, null, $admin);

        return redirect()->route('student.dashboard.index');
    }
}
