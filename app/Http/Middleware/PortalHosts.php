<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends each portal to its own address (config/portals.php).
 *
 *   student.paxhi.org/        -> the student login
 *   staff.paxhi.org/          -> the staff login
 *   paxhi.org/student/...     -> student.paxhi.org/student/...
 *   paxhi.org/admin/...       -> staff.paxhi.org/admin/...
 *   (and either portal opened on the other's host, the same way)
 *
 * Only page visits move: GET or HEAD, not a background (AJAX/JSON) request.
 * A form post, a payment callback or a webhook is never redirected -- a
 * redirected POST arrives as a GET with its data gone. Payment returns and
 * webhooks live under /payment anyway, and the public website, verification
 * pages and shared lookups stay wherever they are asked for.
 *
 * Temporary (302) redirects, so a browser does not remember them for good
 * and the hosts can be changed or switched off later.
 */
class PortalHosts
{
    public function handle(Request $request, Closure $next): Response
    {
        $student = strtolower((string) config('portals.student_host'));
        $staff = strtolower((string) config('portals.staff_host'));

        if ($student === '' || $staff === '' || !in_array($request->method(), ['GET', 'HEAD'], true)
            || $request->ajax() || $request->expectsJson()) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        $first = strtolower(explode('/', trim($request->path(), '/'))[0] ?? '');

        if ($host === $student && $request->path() === '/') {
            return redirect('/student/login', 302);
        }
        if ($host === $staff && $request->path() === '/') {
            return redirect('/admin/login', 302);
        }
        if ($first === 'student' && $host !== $student) {
            return $this->to($student, $request);
        }
        if ($first === 'admin' && $host !== $staff) {
            return $this->to($staff, $request);
        }

        return $next($request);
    }

    protected function to(string $host, Request $request): Response
    {
        return redirect()->away($request->getScheme() . '://' . $host . $request->getRequestUri(), 302);
    }
}
