<?php

namespace App\Testbed;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the TESTBED bar on every page and the NOT VALID mark on every printout.
 *
 * Done to the finished page rather than in the layouts, because receipts,
 * transcripts and slips are whole pages of their own (over a hundred views),
 * and one missed is one that could be passed off as real.
 */
class MarkPages
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        $type = (string) $response->headers->get('Content-Type', 'text/html');
        $html = $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            || $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? false : $response->getContent();

        if (!is_string($html) || stripos($type, 'text/html') === false) {
            return $response;
        }

        $response->setContent(self::mark($html));

        return $response;
    }

    /** The page with the bar and the print mark in it; a fragment is left alone. */
    public static function mark(string $html): string
    {
        if (!preg_match('/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $at = $m[0][1] + strlen($m[0][0]);

        return substr($html, 0, $at) . view('testbed.mark')->render() . substr($html, $at);
    }
}
