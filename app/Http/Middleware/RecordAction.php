<?php

namespace App\Http\Middleware;

use App\Services\Audit\Recorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * One line in the audit trail for what this page was asked to do, and how it
 * ended: done, refused, or stopped by an error. Reading a page leaves no line,
 * except when a file is taken out of the system or the page was not allowed.
 */
class RecordAction
{
    public function __construct(private Recorder $recorder)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $this->recorder->begin($request);
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->recorder->end('failed', Str::limit($e->getMessage(), 300));
            throw $e;
        }

        try {
            [$outcome, $note, $event] = $this->howItEnded($request, $response);
            if ($event) {
                $this->recorder->openNow();
            }
            $line = $this->recorder->end($outcome, $note, $event);
            if ($line) {
                $request->attributes->set('audit_line', $line);
            }
        } catch (\Throwable $e) {
            \Log::warning('Audit trail: an action could not be closed', ['error' => $e->getMessage()]);
        }

        return $response;
    }

    /** After the page has been sent, so nobody waits for it. */
    public function terminate(Request $request, $response): void
    {
        $this->recorder->afterwards($request->attributes->get('audit_line'));
    }

    /** @return array{0:string, 1:?string, 2:?string} outcome, what the system answered, and what to call it if it is not a change */
    private function howItEnded(Request $request, $response): array
    {
        $status = $response->getStatusCode();
        $person = $this->recorder->person($request);
        $route = (string) optional($request->route())->getName();

        if ($status === 403) {
            // A badge that asks every half minute is one refusal, not a hundred.
            $first = $person && Cache::add('audit.refused.' . md5($person['type'] . $person['id'] . $route), 1, 600);

            return ['refused', $this->said($request, $response), $first || !$request->isMethodSafe() ? 'refused' : null];
        }
        if ($status >= 500) {
            $why = $response->exception ?? null;

            return ['failed', $why ? Str::limit(class_basename($why) . ': ' . $why->getMessage(), 300) : null, null];
        }
        if ($status >= 400) {
            return ['stopped', $this->said($request, $response), null];
        }

        if ($person && ($file = $this->fileSent($request, $response, $route)) !== null) {
            return ['done', $file ?: null, 'downloaded'];
        }

        $errors = $request->hasSession() ? $request->session()->get('errors') : null;
        if ($errors && method_exists($errors, 'any') && $errors->any() && !$request->isMethodSafe()) {
            return ['stopped', $errors->first(), null];
        }

        if ($request->isMethodSafe()) {
            return ['done', null, null];
        }

        [$tone, $words] = $this->flashed($request);
        if ($tone === null && $response instanceof \Illuminate\Http\JsonResponse) {
            $data = $response->getData(true);
            $words = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : null;
            $tone = is_array($data) && ($data['success'] ?? $data['ok'] ?? true) === false ? 'error' : null;
        }

        return [$tone === 'error' ? 'stopped' : 'done', $words, null];
    }

    /** The name of the file, '' when it has none, null when the answer is an ordinary page. */
    private function fileSent(Request $request, $response, string $route): ?string
    {
        $disposition = (string) $response->headers->get('Content-Disposition');
        $attached = stripos($disposition, 'attachment') === 0;
        $pdf = str_contains((string) $response->headers->get('Content-Type'), 'application/pdf');
        $printed = $request->isMethod('GET') && preg_match('/(^|[.-])(multi)?print($|[.-])/', $route) && !str_contains($route, 'setting') && $response->isSuccessful();

        if (!$attached && !$pdf && !$printed) {
            return null;
        }
        if (preg_match('/filename\*?="?(?:UTF-8\'\')?([^";]+)/i', $disposition, $m)) {
            return Str::limit(rawurldecode($m[1]), 200);
        }

        return $response instanceof BinaryFileResponse ? $response->getFile()->getFilename() : '';
    }

    private function said(Request $request, $response): ?string
    {
        $why = $response->exception ?? null;

        return $why && $why->getMessage() !== '' ? Str::limit(strip_tags($why->getMessage()), 300) : $this->flashed($request)[1];
    }

    /** What the page told the person: "Payment received", "Not deleted, because…". */
    private function flashed(Request $request): array
    {
        $found = [null, null];
        try {
            foreach (app('flasher.storage_manager')->all() as $envelope) {
                $type = method_exists($envelope, 'getType') ? (string) $envelope->getType() : 'info';
                $found = [$type, Str::limit(trim(strip_tags((string) $envelope->getMessage())), 480)];
                if ($type === 'error') {
                    return $found;
                }
            }
        } catch (\Throwable $e) {
            // no messages kept
        }
        if ($request->hasSession()) {
            foreach (['error', 'success', 'warning'] as $key) {
                if (is_string($request->session()->get($key))) {
                    return [$key, Str::limit(strip_tags($request->session()->get($key)), 480)];
                }
            }
        }

        return $found;
    }
}
