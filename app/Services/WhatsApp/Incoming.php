<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Support\WhatsAppNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What Meta tells the school: what became of each message, what people wrote
 * back, whether a text was approved. Only calls signed with the school's own
 * app secret get this far (WhatsAppWebhookController).
 *
 * News may come twice, late, or in the wrong order; none of that may change
 * the outcome.
 */
class Incoming
{
    public const STOP = ['STOP', 'ARRET', 'ARRÊT', 'UNSUBSCRIBE', 'STOP MESSAGES', 'STOPP', 'STOP IT'];

    public const START = ['START', 'YES', 'OUI', 'COMMENCER'];

    public function __construct(protected Outbox $outbox)
    {
    }

    public static function signed(WhatsAppAccount $account, string $raw, ?string $signature): bool
    {
        $secret = $account->appSecret();

        return $secret && is_string($signature) && str_starts_with($signature, 'sha256=')
            && hash_equals(hash_hmac('sha256', $raw, $secret), substr($signature, 7));
    }

    public function handle(WhatsAppAccount $account, array $payload): void
    {
        $account->forceFill(['last_webhook_at' => now()])->save();
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $field = $change['field'] ?? '';
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->each(fn () => $this->became($account, (array) $status), 'status');
                }
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->each(fn () => $this->wrote($account, (array) $message), 'message');
                }
                if (in_array($field, ['message_template_status_update', 'template_category_update'], true)) {
                    $this->each(fn () => $this->text($account, $field, $value), $field);
                }
            }
        }
    }

    /** One odd event must not make Meta send the whole parcel again. */
    protected function each(callable $do, string $what): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            Log::error('WhatsApp news could not be read', ['what' => $what, 'error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
    }

    protected function became(WhatsAppAccount $account, array $s): void
    {
        $m = WhatsAppMessage::where('direction', 'out')->where('wamid', (string) ($s['id'] ?? ''))->first();
        $new = (string) ($s['status'] ?? '');
        if (!$m || !filled($s['id'] ?? null)) {
            return;
        }
        $at = !empty($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();

        if ($new === 'failed') {
            // Never after it was seen to arrive, and once only.
            if (in_array($m->status, [WhatsAppMessage::DELIVERED, WhatsAppMessage::READ, WhatsAppMessage::FAILED], true)) {
                return;
            }
            $error = (array) ($s['errors'][0] ?? []);
            $code = (string) ($error['code'] ?? '131000');
            $said = (string) (($error['error_data']['details'] ?? '') ?: ($error['message'] ?? ($error['title'] ?? '')));
            $this->outbox->refusedBy($m, $account, $code, Meta::explain($code, $said), Meta::what($code));
            if ($m->number && $code === '130403' && ($person = $m->person())) {
                WhatsAppConsent::answer($person, false, 'reply');
            }

            return;
        }
        if (!isset(WhatsAppMessage::RANK[$new])) {
            return;
        }
        $stamp = ['sent' => 'sent_at', 'delivered' => 'delivered_at', 'read' => 'read_at'][$new] ?? null;
        if ($stamp && !$m->{$stamp}) {
            $m->{$stamp} = $at;
        }
        // Forward only: "sent" arriving after "read" changes nothing.
        if ($m->status !== WhatsAppMessage::FAILED && WhatsAppMessage::RANK[$new] > (WhatsAppMessage::RANK[$m->status] ?? 99)) {
            $m->status = $new;
            $m->error = null;
            $m->error_code = null;
        }
        $m->save();
    }

    protected function wrote(WhatsAppAccount $account, array $in): void
    {
        $wamid = (string) ($in['id'] ?? '');
        $number = WhatsAppNumber::one('+' . preg_replace('/\D+/', '', (string) ($in['from'] ?? '')));
        if ($wamid === '' || !$number || WhatsAppMessage::where('wamid', $wamid)->exists()) {
            return;
        }
        $type = (string) ($in['type'] ?? '');
        if ($type === 'reaction' || $type === 'system') {
            return; // a thumb up needs no answer
        }
        $text = trim((string) ($in['text']['body'] ?? ($in['button']['text'] ?? '')));
        $words = $text !== '' ? $text : '[' . match ($type) {
            'image' => __('a picture'), 'audio' => __('a voice message'), 'document' => __('a document'), 'video' => __('a video'),
            'location' => __('a place'), 'contacts' => __('a contact'), 'sticker' => __('a sticker'), default => __('something that is not text'),
        } . ']';

        // Who has this number: the last person the school wrote to there.
        $last = WhatsAppMessage::where('direction', 'out')->where('number', $number)->latest('id')->first();
        $said = mb_strtoupper(trim(preg_replace('/[\s.!"\'«»]+/u', ' ', $text)));
        $stop = in_array($said, self::STOP, true);

        WhatsAppMessage::create([
            'direction' => 'in', 'kind' => $stop ? 'stop' : 'reply', 'subject_id' => optional($last)->id ?? 0,
            'student_id' => optional($last)->student_id, 'application_id' => optional($last)->application_id, 'user_id' => optional($last)->user_id,
            'to_parent' => (bool) optional($last)->to_parent, 'number' => $number, 'body' => mb_substr($words, 0, 4000), 'wamid' => $wamid,
            'status' => WhatsAppMessage::RECEIVED, 'sent_at' => !empty($in['timestamp']) ? Carbon::createFromTimestamp((int) $in['timestamp']) : now(),
            'seen_at' => $stop ? now() : null, // done by itself: nobody has to answer it
        ]);

        if ($stop) {
            $this->stopped($account, $number);
        } elseif (in_array($said, self::START, true)) {
            $this->again($account, $number);
        }
    }

    /** STOP counts for everybody the school knows at that number. */
    protected function stopped(WhatsAppAccount $account, string $number): void
    {
        foreach ($this->peopleAt($number) as [$person, $parent]) {
            $answer = WhatsAppConsent::of($person);
            WhatsAppConsent::answer($person, $parent ? (bool) optional($answer)->agreed : false, $parent && $answer ? $answer->how : 'reply', null, false);
        }
        WhatsAppMessage::where('direction', 'out')->where('number', $number)->whereIn('status', [WhatsAppMessage::CHECK, WhatsAppMessage::WAITING])
            ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('They asked to stop.')]);
        (new Meta($account))->sendText($number, __('You will get no more messages from us here. Write START if you change your mind.'));
    }

    /** Only for somebody who had stopped by a reply: START opens nothing new. */
    protected function again(WhatsAppAccount $account, string $number): void
    {
        $back = false;
        foreach ($this->peopleAt($number) as [$person, $parent]) {
            $answer = WhatsAppConsent::of($person);
            if (!$parent && $answer && !$answer->agreed && $answer->how === 'reply') {
                WhatsAppConsent::answer($person, true, 'reply');
                $back = true;
            }
        }
        if ($back) {
            WhatsAppMessage::where('direction', 'in')->where('number', $number)->whereNull('seen_at')->latest('id')->limit(1)->update(['seen_at' => now()]);
            (new Meta($account))->sendText($number, __('Thank you. You will get our messages again. Write STOP to end them.'));
        }
    }

    /** @return array<int, array{0: mixed, 1: bool}> person, and whether this is their parent's number */
    protected function peopleAt(string $number): array
    {
        return WhatsAppMessage::where('direction', 'out')->where('number', $number)->whereNotNull('once')
            ->get(['id', 'student_id', 'application_id', 'user_id', 'to_parent'])
            ->unique(fn ($m) => $m->student_id . '|' . $m->application_id . '|' . $m->user_id . '|' . (int) $m->to_parent)
            ->map(fn ($m) => [$m->person(), (bool) $m->to_parent])->filter(fn ($p) => $p[0])->values()->all();
    }

    protected function text(WhatsAppAccount $account, string $field, array $value): void
    {
        foreach (Texts::all() as $kind) {
            if (Texts::name($kind) !== ($value['message_template_name'] ?? '')) {
                continue;
            }
            $account->setTemplate($kind, $field === 'template_category_update'
                ? ['category' => $value['new_category'] ?? null]
                : ['status' => $value['event'] ?? null, 'reason' => ($value['reason'] ?? 'NONE') === 'NONE' ? null : $value['reason']]);
            $account->save();
        }
    }
}
