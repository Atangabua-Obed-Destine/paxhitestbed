<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A person's own answer to "may the school write to you on WhatsApp?", from
 * their own page: student, applicant or staff. Always theirs to change.
 */
class WhatsAppConsentController extends Controller
{
    public function student(Request $request)
    {
        return $this->answer($request, Auth::guard('student')->user());
    }

    public function applicant(Request $request)
    {
        return $this->answer($request, Auth::guard('applicant')->user());
    }

    public function staff(Request $request)
    {
        return $this->answer($request, Auth::guard('web')->user());
    }

    /** A page of its own for staff: most lecturers have no profile page to open. */
    public function mine()
    {
        return view('admin.whatsapp.mine', ['title' => __('WhatsApp messages to me')]);
    }

    protected function answer(Request $request, $person)
    {
        $in = $request->validate(['answer' => 'required|in:yes,no', 'parent' => 'nullable|boolean']);
        $yes = $in['answer'] === 'yes';
        $parents = WhatsAppAccount::current()->setting('parents');
        WhatsAppConsent::answer($person, $yes, 'portal', null, $yes && $parents ? (bool) ($in['parent'] ?? false) : null);

        Flasher::addSuccess($yes ? __('Thank you. We will write to you on WhatsApp.') : __('We will not write to you on WhatsApp.'), __('msg_success'));

        return redirect()->back();
    }
}
