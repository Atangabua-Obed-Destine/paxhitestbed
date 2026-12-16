<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\AppIcons;
use Illuminate\Http\Response;

/**
 * Making the student portal installable.
 *
 * All three of these are served by routes rather than as static files, because
 * the manifest's scope and start_url have to come from APP_URL - this app runs
 * under a sub-path locally and at the root in production, and a manifest whose
 * start_url falls outside its own scope silently refuses to install.
 *
 * The worker is deliberately served from student/sw.js. A service worker's scope
 * is its own directory, so this one CANNOT intercept an admin or applicant
 * request. That safety comes from the URL itself rather than from a rule someone
 * has to remember, which is the only kind of safety worth having here: an admin
 * screen served from a stale cache would be far worse than no PWA at all.
 */
class PwaController extends Controller
{
    /**
     * The manifest, built from the school's own settings.
     */
    public function manifest()
    {
        $setting = Setting::where('status', '1')->first();
        $name = $setting->title ?? config('app.name');

        $manifest = [
            // What an installed copy is known by: kept as it was when the scope had the slash.
            'id' => $this->scope() . '/',
            // "Student" in the name, so beside the staff app (Admin\StaffPwaController)
            // on one phone the two are told apart; the short name is the
            // school's own (PWA_SHORT_NAME, else the app name, e.g. PAXHI),
            // not the full title cut to twelve letters ("PAX HIGHER I").
            'name' => __(':school Student', ['school' => $name]),
            'short_name' => __(':school Student', ['school' => config('pwa.short_name')
                ?: (mb_strlen((string) config('app.name')) <= 12 ? (string) config('app.name') : $this->shorten($name))]),
            'description' => __('The student portal for :school', ['school' => $name]),
            'start_url' => route('student.login'),
            'scope' => $this->scope(),
            'display' => 'standalone',
            'orientation' => 'portrait',
            'theme_color' => config('pwa.theme_color'),
            'background_color' => config('pwa.background_color'),
            'icons' => AppIcons::manifest(),
        ];

        return response()->json($manifest)
            ->header('Content-Type', 'application/manifest+json');
    }

    /**
     * The service worker.
     *
     * Served as a view so the cache version and the URLs it must never touch are
     * resolved here rather than hardcoded in a static file that cannot know the
     * app's base path.
     */
    public function serviceWorker(): Response
    {
        $body = view('student.pwa.sw', [
            'enabled' => (bool) config('pwa.enabled'),
            'version' => (string) config('pwa.version'),
            'scope' => $this->scope(),
            'offlineUrl' => route('student.pwa.offline'),
            'precache' => array_values(array_filter([
                route('student.pwa.offline'),
                AppIcons::url(192),
                AppIcons::url(512),
            ])),
        ])->render();

        return response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // Never let a proxy or the browser hold on to the worker itself, or
            // the kill switch could not reach a phone that already has it.
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            // Without this a worker may only take the directory it is served
            // from, /student/, which leaves out the dashboard at /student.
            'Service-Worker-Allowed' => $this->scopePath(),
        ]);
    }

    /**
     * What a student sees with no connection.
     *
     * The only page the worker keeps, so it carries nothing personal - just the
     * school, how to reach them, and what needs a connection.
     */
    public function offline()
    {
        return view('student.pwa.offline', [
            'setting' => Setting::where('status', '1')->first(),
        ]);
    }

    /**
     * The absolute scope: the student portal, and nothing else. No closing
     * slash: the dashboard is /student itself, and "/student/" leaves it out.
     */
    protected function scope(): string
    {
        return rtrim(url('student'), '/');
    }

    /**
     * The same, as a path, for the Service-Worker-Allowed header.
     */
    protected function scopePath(): string
    {
        $path = parse_url($this->scope(), PHP_URL_PATH);

        return $path ?: '/student';
    }

    protected function shorten(string $name): string
    {
        return mb_strlen($name) <= 12 ? $name : mb_substr($name, 0, 12);
    }
}
