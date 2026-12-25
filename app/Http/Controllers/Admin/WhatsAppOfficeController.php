<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\Meta;
use App\Services\WhatsApp\Outbox;
use App\Services\WhatsApp\Texts;
use App\Support\WhatsAppNumber;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The office's side of the automatic WhatsApp messages: the lists to check
 * before they go, what became of every message, what people wrote back, and
 * the settings.
 */
class WhatsAppOfficeController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:whatsapp-view', ['only' => ['index', 'batch']]);
        $this->middleware('permission:whatsapp-send', ['only' => ['letGo', 'drop', 'reply', 'seen', 'recordAnswer']]);
        $this->middleware('permission:whatsapp-setting', ['only' => ['settings', 'save', 'connect', 'check', 'register', 'askApproval', 'test', 'disconnect']]);
    }

    public function index(Request $request, Outbox $outbox)
    {
        $account = WhatsAppAccount::current();
        $show = in_array($request->query('show'), ['waiting', 'gone', 'problems', 'hand'], true) ? $request->query('show') : null;
        $word = trim((string) $request->query('q'));

        $messages = WhatsAppMessage::with(['student', 'application', 'staff', 'creator'])->where('direction', 'out')
            ->where('status', '!=', WhatsAppMessage::CHECK)
            ->when($show === 'waiting', fn ($q) => $q->whereIn('status', [WhatsAppMessage::WAITING, WhatsAppMessage::SENDING]))
            ->when($show === 'gone', fn ($q) => $q->whereIn('status', [WhatsAppMessage::SENT, WhatsAppMessage::DELIVERED, WhatsAppMessage::READ]))
            ->when($show === 'problems', fn ($q) => $q->whereIn('status', [WhatsAppMessage::FAILED, WhatsAppMessage::UNSURE, WhatsAppMessage::SKIPPED]))
            ->when($show === 'hand', fn ($q) => $q->where('status', WhatsAppMessage::OPENED))
            ->when($word !== '', function ($q) use ($word) {
                $digits = preg_replace('/\D+/', '', $word);
                $named = fn ($s) => $s->where(DB::raw("CONCAT(first_name, ' ', last_name)"), 'like', "%{$word}%");
                $q->where(fn ($w) => $w->whereHas('student', $named)->orWhereHas('staff', $named)->orWhereHas('application', $named)
                    ->when(strlen($digits) >= 6, fn ($x) => $x->orWhere('number', 'like', "%{$digits}%")));
            })
            ->orderByDesc('id')->paginate(30)->withQueryString();

        $active = Student::where('status', '1');
        $answers = WhatsAppConsent::where('person_type', WhatsAppConsent::STUDENT)->whereIn('person_id', (clone $active)->select('id'))
            ->selectRaw('sum(agreed = 1) as yes, sum(agreed = 0) as no')->first();

        return view('admin.whatsapp.index', [
            'title' => __('WhatsApp messages'),
            'account' => $account,
            'messages' => $messages,
            'show' => $show,
            'lists' => WhatsAppBatch::toCheck()->withCount('messages')->orderBy('id')->get(),
            'replies' => WhatsAppMessage::with(['student', 'application', 'staff'])->where('direction', 'in')->where('kind', 'reply')
                ->whereNull('seen_at')->orderByDesc('id')->limit(50)->get(),
            'waiting' => WhatsAppMessage::where('status', WhatsAppMessage::WAITING)->count(),
            'today' => count($outbox->reachedToday()),
            'closed' => $account->ready() ? Outbox::closedNow($account, now()) : null,
            'students' => ['all' => $active->count(), 'yes' => (int) $answers->yes, 'no' => (int) $answers->no],
        ]);
    }

    /** One list, message by message, before it goes. */
    public function batch(WhatsAppBatch $batch)
    {
        return view('admin.whatsapp.batch', [
            'title' => $batch->title,
            'batch' => $batch->load('decider'),
            'account' => WhatsAppAccount::current(),
            'messages' => $batch->messages()->with(['student', 'application', 'staff'])->orderBy('id')->get(),
        ]);
    }

    public function letGo(Request $request, WhatsAppBatch $batch)
    {
        $in = $request->validate(['messages' => 'required|array|min:1', 'messages.*' => 'integer'],
            ['messages.required' => __('Tick at least one person, or drop the whole list.')]);

        $n = DB::transaction(function () use ($batch, $in) {
            // Two people pressing at once: the second finds it done.
            $mine = WhatsAppBatch::where('id', $batch->id)->where('status', WhatsAppBatch::CHECK)
                ->update(['status' => WhatsAppBatch::SENT, 'decided_by' => Auth::id(), 'decided_at' => now()]);
            if (!$mine) {
                return null;
            }
            $n = $batch->messages()->where('status', WhatsAppMessage::CHECK)->whereIn('id', $in['messages'])
                ->update(['status' => WhatsAppMessage::WAITING, 'created_by' => Auth::id()]);
            $batch->messages()->where('status', WhatsAppMessage::CHECK)
                ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('Unticked by the office.')]);

            return $n;
        });

        if ($n === null) {
            Flasher::addInfo(__('Somebody has already decided about this list.'), __('msg_info'));
        } else {
            $closed = Outbox::closedNow(WhatsAppAccount::current(), now());
            Flasher::addSuccess(trans_choice('{1} 1 message is on its way.|[2,*] :count messages are on their way, one after the other.', $n, ['count' => $n])
                . ($closed ? ' ' . $closed : ''), __('msg_success'));
        }

        return redirect()->route('admin.whatsapp-office.index');
    }

    public function drop(WhatsAppBatch $batch)
    {
        $mine = WhatsAppBatch::where('id', $batch->id)->where('status', WhatsAppBatch::CHECK)
            ->update(['status' => WhatsAppBatch::DROPPED, 'decided_by' => Auth::id(), 'decided_at' => now()]);
        if ($mine) {
            $batch->messages()->where('status', WhatsAppMessage::CHECK)
                ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('The office dropped the list.')]);
            Flasher::addSuccess(__('Nobody on this list will be written to.'), __('msg_success'));
        }

        return redirect()->route('admin.whatsapp-office.index');
    }

    /** An answer in the office's own words, from the school's number; WhatsApp allows it for a day. */
    public function reply(Request $request, WhatsAppMessage $message)
    {
        abort_unless($message->direction === 'in', 404);
        $in = $request->validate(['text' => 'required|string|max:1000']);
        $back = redirect()->to(route('admin.whatsapp-office.index') . '#replies');
        $account = WhatsAppAccount::current();
        if (!$account->ready() || !$message->sent_at || $message->sent_at->lte(now()->subDay())) {
            Flasher::addError($account->ready() ? __('More than a day has passed since they wrote, so WhatsApp does not allow an answer any more.')
                : ($account->problem ?: __('WhatsApp is switched off.')), __('msg_error'));

            return $back->withInput();
        }
        // Two people answering at once, or one pressing twice: one answer goes.
        if (!WhatsAppMessage::where('id', $message->id)->whereNull('seen_at')->update(['seen_at' => now()])) {
            Flasher::addInfo(__('Somebody has already dealt with this message.'), __('msg_info'));

            return $back;
        }

        $answer = WhatsAppAccount::training()
            ? ['ok' => true, 'json' => [], 'code' => null, 'words' => __('Training copy: nothing was really sent.'), 'what' => null]
            : (new Meta($account))->sendText($message->number, trim($in['text']));
        WhatsAppMessage::create([
            'direction' => 'out', 'kind' => 'text', 'subject_id' => $message->id, 'student_id' => $message->student_id,
            'application_id' => $message->application_id, 'user_id' => $message->user_id, 'to_parent' => $message->to_parent,
            'number' => $message->number, 'body' => trim($in['text']), 'created_by' => Auth::id(),
            'status' => $answer['ok'] ? WhatsAppMessage::SENT : ($answer['what'] === 'unsure' ? WhatsAppMessage::UNSURE : WhatsAppMessage::FAILED),
            'sent_at' => $answer['ok'] ? now() : null, 'wamid' => $answer['json']['messages'][0]['id'] ?? null,
            'error_code' => $answer['code'], 'error' => $answer['words'],
        ]);
        if ($answer['ok']) {
            Flasher::addSuccess(__('Your answer was sent.'), __('msg_success'));

            return $back;
        }
        if ($answer['what'] !== 'unsure') {
            WhatsAppMessage::where('id', $message->id)->update(['seen_at' => null]);
        }
        Flasher::addError($answer['words'], __('msg_error'));

        return $back->withInput();
    }

    /** A reply was read and dealt with. */
    public function seen(WhatsAppMessage $message)
    {
        abort_unless($message->direction === 'in', 404);
        $message->update(['seen_at' => now()]);

        return redirect()->to(route('admin.whatsapp-office.index') . '#replies');
    }

    /** What a student said at the desk or on paper. */
    public function recordAnswer(Request $request, Student $student)
    {
        $in = $request->validate(['answer' => 'required|in:yes,no']);
        WhatsAppConsent::answer($student, $in['answer'] === 'yes', 'office', Auth::id());
        Flasher::addSuccess(__('The answer was saved.'), __('msg_success'));

        return redirect()->back();
    }

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    */

    public function settings()
    {
        return view('admin.whatsapp.settings', ['title' => __('WhatsApp settings'), 'account' => WhatsAppAccount::current()]);
    }

    /** What is sent, when, and to whom. */
    public function save(Request $request)
    {
        $rules = [
            'enabled' => 'nullable|boolean', 'ask' => 'nullable|boolean', 'parents' => 'nullable|boolean', 'sunday' => 'nullable|boolean',
            'days_before_1' => 'required|integer|min:0|max:60', 'days_before_2' => 'nullable|integer|min:0|max:60',
            'late_every' => 'required|integer|min:3|max:90', 'late_times' => 'required|integer|min:1|max:12',
            'deadline_1' => 'required|integer|min:0|max:30', 'deadline_2' => 'nullable|integer|min:0|max:30',
            'from' => 'required|date_format:H:i', 'until' => 'required|date_format:H:i|after:from',
        ];
        foreach (Texts::kinds() as $kind) {
            $rules["modes.{$kind}"] = ['nullable', Rule::in(Texts::modes($kind))];
        }
        $in = $request->validate($rules, ['until.after' => __('The last hour must come after the first.')]);

        $account = WhatsAppAccount::current();
        $on = (bool) ($in['enabled'] ?? false);
        if ($on && !$account->connected() && !WhatsAppAccount::training()) {
            $on = false;
            Flasher::addWarning(__('Saved, but not switched on: connect the school\'s number first.'), __('msg_warning'));
        }
        $days = fn ($a, $b) => collect([$a, $b])->filter(fn ($d) => $d !== null && $d !== '')->map(fn ($d) => (int) $d)->unique()->sortDesc()->values()->all();

        $account->fill([
            'enabled' => $on,
            'modes' => collect(Texts::kinds())->mapWithKeys(fn ($k) => [$k => $in['modes'][$k] ?? WhatsAppAccount::OFF])->all(),
            'settings' => [
                'ask' => (bool) ($in['ask'] ?? false),
                'parents' => (bool) ($in['parents'] ?? false),
                'sunday' => (bool) ($in['sunday'] ?? false),
                'days_before' => $days($in['days_before_1'], $in['days_before_2'] ?? null),
                'late_every' => (int) $in['late_every'],
                'late_times' => (int) $in['late_times'],
                'deadline_days' => $days($in['deadline_1'], $in['deadline_2'] ?? null),
                'from' => $in['from'],
                'until' => $in['until'],
            ],
            'updated_by' => Auth::id(),
        ])->save();
        $this->log($account, 'WhatsApp: choices saved (' . ($on ? 'on' : 'off') . ')');
        Flasher::addSuccess(__('Saved.'), __('msg_success'));

        return redirect()->route('admin.whatsapp-office.settings');
    }

    /** The numbers and keys from Meta. */
    public function connect(Request $request)
    {
        $account = WhatsAppAccount::current();
        $in = $request->validate([
            'phone_number_id' => ['required', 'regex:/^\d{5,40}$/'],
            'waba_id' => ['required', 'regex:/^\d{5,40}$/'],
            'access_token' => [$account->token() ? 'nullable' : 'required', 'string', 'min:40', 'max:1000', 'regex:/^\S+$/'],
            'app_secret' => [$account->appSecret() ? 'nullable' : 'required', 'regex:/^[a-f0-9]{32}$/i'],
        ], [
            'phone_number_id.regex' => __('The phone number ID has only digits. It is not the phone number itself.'),
            'waba_id.regex' => __('The account ID has only digits.'),
            'access_token.min' => __('That is too short for an access token.'),
            'access_token.regex' => __('The token has no spaces or new lines in it.'),
            'app_secret.regex' => __('The app secret is 32 letters and digits.'),
        ]);

        // Another account starts afresh: the old one's approvals mean nothing for it.
        if ($account->waba_id && $account->waba_id !== $in['waba_id']) {
            $account->templates = [];
            $account->limit_tier = null;
        }
        $account->fill(['phone_number_id' => $in['phone_number_id'], 'waba_id' => $in['waba_id'], 'updated_by' => Auth::id()]);
        foreach (['access_token', 'app_secret'] as $key) {
            if (filled($in[$key] ?? null)) {
                $account->{$key} = trim($in[$key]);
            }
        }
        $account->save();
        $this->log($account, 'WhatsApp: connection saved');

        return $this->check();
    }

    public function check()
    {
        $r = (new Meta(WhatsAppAccount::current()))->check();
        $r['ok'] ? Flasher::addSuccess($r['words'], __('msg_success')) : Flasher::addError($r['words'], __('msg_error'));

        return redirect()->to(route('admin.whatsapp-office.settings') . '#connection');
    }

    public function register(Request $request)
    {
        $in = $request->validate(['pin' => 'required|digits:6'], ['pin.digits' => __('Exactly six digits.')]);
        $r = (new Meta(WhatsAppAccount::current()))->register($in['pin']);
        if (!$r['ok']) {
            Flasher::addError($r['words'], __('msg_error'));

            return redirect()->to(route('admin.whatsapp-office.settings') . '#connection');
        }
        $this->log(WhatsAppAccount::current(), 'WhatsApp: number registered');
        Flasher::addSuccess(__('The number is registered. Keep the six digits with the school\'s papers.'), __('msg_success'));

        return $this->check();
    }

    public function askApproval()
    {
        $r = (new Meta(WhatsAppAccount::current()))->askApproval();
        if ($r['sent']) {
            Flasher::addSuccess(trans_choice('{1} 1 text was handed to Meta.|[2,*] :count texts were handed to Meta.', $r['sent'], ['count' => $r['sent']])
                . ' ' . __('It usually answers within a day.'), __('msg_success'));
        }
        foreach ($r['problems'] as $problem) {
            Flasher::addError($problem, __('msg_error'));
        }
        if (!$r['sent'] && !$r['problems']) {
            Flasher::addInfo(__('Meta already has every text. Their state is up to date.'), __('msg_info'));
        }

        return redirect()->route('admin.whatsapp-office.settings');
    }

    /** One approved text, with made-up values, to a number the person types: their own. */
    public function test(Request $request)
    {
        $in = $request->validate(['number' => 'required|string|max:30']);
        $number = WhatsAppNumber::one($in['number']);
        $account = WhatsAppAccount::current();
        $kind = collect(Texts::all())->first(fn ($k) => $account->approved($k));

        if (WhatsAppAccount::training()) {
            Flasher::addError(__('The training copy never sends.'), __('msg_error'));
        } elseif (!$number) {
            Flasher::addError(__('That is not a mobile number.'), __('msg_error'));
        } elseif (!$kind) {
            Flasher::addError(__('Meta has not approved a text yet, so there is nothing to test with.'), __('msg_error'));
        } else {
            $values = Texts::example($kind);
            $answer = (new Meta($account))->sendTemplate($number, $kind, $values);
            WhatsAppMessage::create([
                'direction' => 'out', 'kind' => 'test', 'subject_id' => 0, 'user_id' => Auth::id(), 'number' => $number,
                'body' => Texts::fill($kind, $values), 'template' => Texts::name($kind), 'created_by' => Auth::id(),
                'status' => $answer['ok'] ? WhatsAppMessage::SENT : ($answer['what'] === 'unsure' ? WhatsAppMessage::UNSURE : WhatsAppMessage::FAILED),
                'sent_at' => $answer['ok'] ? now() : null, 'wamid' => $answer['json']['messages'][0]['id'] ?? null,
                'error_code' => $answer['code'], 'error' => $answer['words'],
            ]);
            $answer['ok']
                ? Flasher::addSuccess(__('Sent. Look at the phone: it is an example with a made-up name.'), __('msg_success'))
                : Flasher::addError($answer['words'], __('msg_error'));
        }

        return redirect()->to(route('admin.whatsapp-office.settings') . '#connection');
    }

    /** Forget the keys. What was sent stays on record. */
    public function disconnect()
    {
        $account = WhatsAppAccount::current();
        $account->forceFill([
            'enabled' => false, 'phone_number_id' => null, 'waba_id' => null, 'access_token' => null, 'app_secret' => null,
            'display_number' => null, 'verified_name' => null, 'quality' => null, 'limit_tier' => null, 'templates' => [],
            'problem_code' => null, 'problem' => null, 'checked_at' => null, 'webhook_verified_at' => null, 'updated_by' => Auth::id(),
        ])->save();
        $this->log($account, 'WhatsApp: disconnected');
        Flasher::addSuccess(__('Disconnected. No message goes any more.'), __('msg_success'));

        return redirect()->route('admin.whatsapp-office.settings');
    }

    /** In the audit trail, without the keys. */
    protected function log(WhatsAppAccount $account, string $what): void
    {
        \App\Models\AuditLog::create([
            'user_id' => Auth::id(), 'user_type' => \App\User::class, 'event' => 'updated', 'auditable_type' => WhatsAppAccount::class,
            'auditable_id' => $account->id, 'new_values' => ['enabled' => $account->enabled, 'modes' => $account->modes, 'settings' => $account->settings],
            'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'url' => request()->url(), 'description' => $what,
        ]);
    }
}
