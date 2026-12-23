<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Leaves a short-lived mark in the browser when the answer is a file to save.
 *
 * A download never replaces the page, and the browser tells the page nothing
 * about it, so a loading screen could not know the wait was over: it used to
 * give up after 15 seconds, on slow pages as well as on files. The loading
 * screen (partials/loading-screen) looks for this mark and closes on it.
 *
 * The cookie says only that a file was sent; its value means nothing.
 */
class MarkFileDownload
{
    public const COOKIE = 'file_sent';

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (stripos((string) $response->headers->get('Content-Disposition'), 'attachment') === 0) {
            $response->headers->setCookie(Cookie::create(
                self::COOKIE, '1', time() + 120, '/', null, $request->isSecure(), false, false, 'lax'
            ));
        }

        return $response;
    }

    /** For the few places that send a file with header() and exit. */
    public static function markNow(): void
    {
        setcookie(self::COOKIE, '1', ['expires' => time() + 120, 'path' => '/', 'secure' => request()->isSecure(), 'httponly' => false, 'samesite' => 'Lax']);
    }
}
