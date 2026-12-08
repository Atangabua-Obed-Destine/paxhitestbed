<?php

namespace App\Services\Activity;

use App\Models\ActivitySetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Ask" in the activity bubble: one question, answered by Gemini from the
 * person's own brief (AskBrief), as JSON {answer, links, follow_up}. The last
 * three exchanges come from the page (kept in the browser tab); nothing of the
 * conversation is stored here. Each question is counted (ask_questions) for
 * the daily limit set on the Activity bubble settings screen.
 */
class AskService
{
    public const PER_MINUTE = 6;

    /** Lighter models tried when the chosen one is busy (Gemini's free tier is turned away first). */
    public const BACKUP_MODELS = ['gemini-3.5-flash-lite', 'gemini-2.5-flash-lite'];

    public const BUDGET_SECONDS = 30;

    public function left(string $portal, $person): int
    {
        $used = DB::table('ask_questions')->where('portal', $portal)->where('person_id', $person->getKey())
            ->where('created_at', '>=', today())->count();

        return max(0, ActivitySetting::current()->limitFor($portal) - $used);
    }

    /** @return array{ok: bool, html?: string, text?: string, links?: array, follow_up?: array, message?: string, left: int} */
    public function ask(string $portal, $person, string $question, array $history = [], string $page = ''): array
    {
        $question = trim(mb_substr($question, 0, 600));
        $left = $this->left($portal, $person);

        if (!Activity::askOn($portal)) {
            return ['ok' => false, 'message' => __('Ask is switched off.'), 'left' => $left];
        }
        if ($question === '') {
            return ['ok' => false, 'message' => __('Type a question first.'), 'left' => $left];
        }
        if ($left <= 0) {
            return ['ok' => false, 'message' => __('You have used all your questions for today. Ask again tomorrow.'), 'left' => 0];
        }
        $limiter = 'ask:' . $portal . ':' . $person->getKey();
        if (RateLimiter::tooManyAttempts($limiter, self::PER_MINUTE)) {
            return ['ok' => false, 'message' => __('Too many questions at once. Wait a minute and ask again.'), 'left' => $left];
        }
        RateLimiter::hit($limiter, 60);

        $brief = app(AskBrief::class)->for($portal, $person);
        $id = DB::table('ask_questions')->insertGetId(['portal' => $portal, 'person_id' => $person->getKey(), 'answered' => false, 'created_at' => now()]);

        try {
            $raw = $this->complete($this->system($portal, $brief), $this->user($question, $history, $page));
        } catch (\Throwable $e) {
            Log::warning('Ask: no answer', ['portal' => $portal, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => __('Ask could not answer just now. Please try again in a moment.'), 'left' => $left - 1];
        }

        $answer = $this->parse($raw, $brief['links']);
        DB::table('ask_questions')->where('id', $id)->update(['answered' => true]);

        return ['ok' => true, 'left' => $left - 1] + $answer;
    }

    protected function system(string $portal, array $brief): string
    {
        $who = [
            'staff' => 'a member of staff of the school, in the staff portal',
            'student' => 'a student of the school, in the student portal',
            'applicant' => 'someone applying to the school, in the application portal',
        ][$portal];
        $links = collect($brief['links'])->map(fn ($l, $k) => $k . ' = ' . $l[0])->implode("\n");

        return <<<TXT
You are "Ask", the assistant in the activity bubble of the school's management system. You are talking to {$who}.
Answer ONLY from the facts below, which are this person's own records as of now. If the answer is not in the facts, say plainly that you cannot see it here and point to the screen where they can, or say who to ask (their department, the bursary, admissions). Never invent figures, dates, marks, names or rules. Amounts are in {$brief['facts']['currency']}.
Be short and concrete: one to four sentences, or a short list. Plain words, no jargon. Reply in the language of the question (English or French).
You cannot change anything: to do something, the person uses the screen you point them to.
Reply with JSON only: {"answer": "...", "links": ["key", ...], "follow_up": ["...", ...]}
- answer: the reply. You may use **bold** and lines starting with "- " for a list.
- links: up to 3 keys from the list of screens below that help with this question; [] if none.
- follow_up: up to 3 short questions the person might ask next, answerable from the facts; [] if none.

Screens (key = name):
{$links}

Facts (JSON):
TXT
            . json_encode($brief['facts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    protected function user(string $question, array $history, string $page): string
    {
        $lines = [];
        foreach (array_slice($history, -3) as $h) {
            if (is_array($h) && isset($h['q'], $h['a'])) {
                $lines[] = 'Earlier question: ' . mb_substr((string) $h['q'], 0, 600) . "\nEarlier answer: " . mb_substr((string) $h['a'], 0, 1200);
            }
        }
        if ($page !== '') {
            $lines[] = 'The page they are on: ' . mb_substr($page, 0, 150);
        }
        $lines[] = 'Question: ' . $question;

        return implode("\n\n", $lines);
    }

    /** Gemini, asked for JSON; a busy model gives way to a lighter one inside one time budget. */
    protected function complete(string $system, string $user): string
    {
        $key = (string) config('services.gemini.api_key');
        if ($key === '') {
            throw new \RuntimeException('No Gemini key');
        }
        $chosen = (string) config('services.gemini.model', 'gemini-3.5-flash');
        $models = array_values(array_unique(array_merge([Cache::get('ask_gemini_good', $chosen), $chosen], self::BACKUP_MODELS)));
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $last = null;

        foreach ($models as $model) {
            $budget = (int) floor($deadline - microtime(true));
            if ($budget < 4) {
                break;
            }
            try {
                $r = Http::timeout(min(20, $budget))->acceptJson()->withHeaders(['x-goog-api-key' => $key])->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
                    [
                        'systemInstruction' => ['parts' => [['text' => $system]]],
                        'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.2, 'maxOutputTokens' => 2048],
                    ]
                );
            } catch (ConnectionException $e) {
                $last = $e;
                continue;
            }
            if ($r->successful()) {
                $text = collect($r->json('candidates.0.content.parts') ?? [])
                    ->reject(fn ($p) => !empty($p['thought']))->pluck('text')->filter()->implode('');
                if (trim($text) !== '') {
                    Cache::put('ask_gemini_good', $model, 600);

                    return $text;
                }
                $last = new \RuntimeException('Empty answer from ' . $model);
                continue;
            }
            $last = new \RuntimeException('Gemini ' . $r->status() . ' (' . $model . '): ' . mb_substr((string) $r->json('error.message', $r->body()), 0, 200));
            // a refused key or a used-up daily quota will not get better with another model
            if (in_array($r->status(), [401, 403], true)) {
                break;
            }
        }

        throw $last ?: new \RuntimeException('Gemini: no model answered');
    }

    /** The model's JSON, made safe: escaped text with bold and lists, links only from the allowed keys. */
    public function parse(string $raw, array $allowed): array
    {
        $raw = trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($raw)));
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = ['answer' => $raw];
        }
        $text = trim((string) ($data['answer'] ?? ''));
        if ($text === '') {
            $text = __('I could not find an answer to that here.');
        }

        $links = [];
        foreach (array_slice((array) ($data['links'] ?? []), 0, 3) as $key) {
            if (is_string($key) && isset($allowed[$key])) {
                $links[] = $allowed[$key];
            }
        }
        $follow = array_values(array_filter(array_map(fn ($f) => is_string($f) ? trim(mb_substr($f, 0, 120)) : '',
            array_slice((array) ($data['follow_up'] ?? []), 0, 3))));

        return ['html' => static::html($text), 'text' => $text, 'links' => $links, 'follow_up' => $follow];
    }

    /** Escaped paragraphs and "- " lists, with **bold**. */
    public static function html(string $text): string
    {
        $out = '';
        $list = false;
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            $isItem = (bool) preg_match('/^[-*•]\s+/', $line);
            if ($isItem && !$list) {
                $out .= '<ul>';
                $list = true;
            } elseif (!$isItem && $list) {
                $out .= '</ul>';
                $list = false;
            }
            if ($line === '') {
                continue;
            }
            $safe = preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', e(preg_replace('/^[-*•]\s+/', '', $line)));
            $out .= $isItem ? '<li>' . $safe . '</li>' : '<p>' . $safe . '</p>';
        }

        return $out . ($list ? '</ul>' : '');
    }
}
