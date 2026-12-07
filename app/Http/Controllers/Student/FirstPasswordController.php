<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

/**
 * First sign-in with a temporary password: the student chooses their own,
 * and may add an email address if the school had none for them (they need
 * one to reset a forgotten password themselves).
 */
class FirstPasswordController extends Controller
{
    public function show()
    {
        $student = Auth::guard('student')->user();
        if (!$student->must_change_password) {
            return redirect()->route('student.dashboard.index');
        }

        return view('student.first-password', ['student' => $student]);
    }

    public function store(Request $request)
    {
        $student = Student::findOrFail(Auth::guard('student')->id());
        if (!$student->must_change_password) {
            return redirect()->route('student.dashboard.index');
        }

        $rules = ['password' => 'required|string|confirmed|min:8|max:255'];
        if (empty($student->email)) {
            $rules['email'] = 'nullable|email|max:191|unique:students,email';
        }
        $request->validate($rules, [
            'password.min' => __('Your password needs at least 8 characters.'),
            'password.confirmed' => __('The two passwords are not the same.'),
            'email.unique' => __('That email address belongs to another student. Use your own.'),
        ]);

        if (Hash::check($request->password, $student->password)) {
            return back()->withErrors(['password' => __('Choose a new password, not the one on your slip.')]);
        }

        $student->password = Hash::make($request->password);
        $student->password_text = Crypt::encryptString($request->password);
        $student->must_change_password = false;
        if (empty($student->email) && $request->filled('email')) {
            $student->email = mb_strtolower(trim($request->email));
        }
        $student->save();
        Auth::guard('student')->setUser($student);

        AuditLog::create([
            'user_id' => $student->id,
            'user_type' => get_class($student),
            'event' => 'password_chosen',
            'auditable_type' => get_class($student),
            'auditable_id' => $student->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'url' => $request->fullUrl(),
            'description' => 'Student chose their own password at first sign-in',
        ]);

        $request->session()->regenerate();

        return redirect()->route('student.dashboard.index')
            ->with('success', __('Your password is set. Use it from now on.'));
    }
}
