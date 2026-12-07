<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A student signed in with a temporary password (printed on an activation
 * slip, or set by the school) chooses their own before anything else.
 *
 * Staff using "Login as student" are let through: the password is the
 * student's to choose, not theirs.
 */
class RequireOwnPassword
{
    /** Pages a student may still reach before choosing a password. */
    private const OPEN = [
        'student.first-password.show',
        'student.first-password.store',
        'student.leave-impersonation',
        'student.pwa.manifest',
        'student.pwa.sw',
        'student.pwa.offline',
    ];

    public function handle(Request $request, Closure $next)
    {
        $student = Auth::guard('student')->user();

        if ($student
            && $student->must_change_password
            && !$request->session()->has('impersonate_admin_id')
            && !in_array(optional($request->route())->getName(), self::OPEN, true)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('Choose your own password first.')], 409);
            }

            return redirect()->route('student.first-password.show');
        }

        return $next($request);
    }
}
