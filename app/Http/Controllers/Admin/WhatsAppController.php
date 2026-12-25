<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Student;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\MessageWriter;
use App\Services\WhatsApp\Texts;
use App\Support\WhatsAppNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Send on WhatsApp": the message about to be read by a student, and the note
 * that it was opened. The sending itself is done by the member of staff, in
 * their own WhatsApp.
 */
class WhatsAppController extends Controller
{
    public function __construct(protected MessageWriter $writer)
    {
    }

    public function show(string $kind, int $id)
    {
        $this->guard($kind);
        $made = $this->writer->write($kind, $id);
        $person = $made['person'];
        $before = $this->writer->before($kind, $id);
        $auto = $this->writer->sentByItself($kind, $person);
        $numbers = $person ? MessageWriter::numbers($person) : [];

        return response()->json([
            'name' => MessageWriter::name($person),
            'numbers' => array_map(fn ($n) => ['value' => $n, 'label' => WhatsAppNumber::show($n)], $numbers),
            'typed' => (string) optional($person)->phone,
            'edit_url' => $person instanceof Student && Auth::guard('web')->user()->can('student-edit')
                ? route('admin.student.edit', $person->id) : null,
            'text' => $made['text'],
            'why' => $made['why'],
            'warnings' => $made['warnings'],
            'before' => $before ? __('Opened in WhatsApp on :date by :name.', [
                'date' => $before->created_at->format('d M Y H:i'),
                'name' => trim(optional($before->creator)->first_name . ' ' . optional($before->creator)->last_name) ?: __('Unknown'),
            ]) : null,
            'auto' => $auto ? __('The system already sent ":what" on :date (:state).', [
                'what' => Texts::label($auto->kind), 'date' => $auto->sent_at->format('d M Y H:i'), 'state' => mb_strtolower($auto->statusLabel()),
            ]) : null,
            // The training copy never writes to anybody: its numbers are made
            // up, and one of them could be somebody's.
            'training' => (bool) config('testbed.enabled'),
        ]);
    }

    /** They pressed "Open WhatsApp": kept, so a colleague sees it was done. */
    public function opened(Request $request, string $kind, int $id)
    {
        $this->guard($kind);
        $in = $request->validate(['number' => 'required|string|max:20', 'text' => 'required|string|max:4000']);
        $person = $this->writer->write($kind, $id)['person'];
        abort_unless($person && in_array($in['number'], MessageWriter::numbers($person), true), 422);

        WhatsAppMessage::create([
            'kind' => $kind,
            'subject_id' => $id,
            'student_id' => $person instanceof Student ? $person->id : null,
            'application_id' => $person instanceof Application ? $person->id : null,
            'number' => $in['number'],
            'body' => $in['text'],
            'status' => 'opened',
            'created_by' => Auth::guard('web')->id(),
        ]);

        return response()->json(['ok' => true]);
    }

    protected function guard(string $kind): void
    {
        abort_unless(isset(MessageWriter::RIGHTS[$kind]), 404);
        abort_unless(MessageWriter::allowed(Auth::guard('web')->user(), $kind), 403);
    }
}
