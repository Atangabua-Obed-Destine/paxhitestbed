<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * A message such as "not deleted, because…" waits in the session for the next
 * page. The pages also ask small questions in the background (new messages,
 * badges, still signed in?), and one arriving between the action and the page
 * used the message up, so nobody saw it. Those requests now leave it waiting.
 */
class KeepMessages
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->hasSession() && $request->isMethod('GET') && ($request->ajax() || $request->expectsJson())) {
            $request->session()->reflash();
        }

        return $next($request);
    }
}
