<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\AppIcons;
use Illuminate\Http\Response;

/**
 * Making the staff portal installable, as its own app.
 *
 * The scope is /admin, so it is the staff portal and nothing else: without a
 * closing slash, because the dashboard is /admin itself and "/admin/" would
 * leave it outside its own app. On its own host (config/portals.php, staff.paxhi.org) it
 * installs separately from the student app, with its own name, and keeps
 * its own login.
 *
 * The worker caches nothing but static files and one offline page. Staff
 * screens carry money, marks and personal records: a stale one from a cache
 * is far worse than none, so every page is fetched live.
 */
class StaffPwaController extends Controller
{
    public function manifest()
    {
        $setting = Setting::where('status', '1')->first();
        $name = $setting->title ?? config('app.name');
        // The school's short name (PWA_SHORT_NAME, else the app's own name, e.g.
        // PAXHI) -- "PAX HIGHER I Staff" is what the full title cut to fit gave.
        $appName = (string) config('app.name');
        $short = config('pwa.short_name') ?: (mb_strlen($appName) <= 12 ? $appName : mb_substr($name, 0, 12));

        return response()->json([
            // What an installed copy is known by: kept as it was when the scope had the slash.
            'id' => $this->scope() . '/',
            'name' => __(':school Staff', ['school' => $name]),
            'short_name' => __(':school Staff', ['school' => $short]),
            'description' => __('The staff portal for :school', ['school' => $name]),
            'start_url' => route('login'),
            'scope' => $this->scope(),
            'display' => 'standalone',
            'theme_color' => config('pwa.staff_theme_color', '#1a1a1a'),
            'background_color' => config('pwa.background_color'),
            'icons' => AppIcons::manifest(),
        ])->header('Content-Type', 'application/manifest+json');
    }

    public function serviceWorker(): Response
    {
        $body = view('admin.pwa.sw', [
            'enabled' => (bool) config('pwa.enabled'),
            'version' => (string) config('pwa.version'),
            'offlineUrl' => route('admin.pwa.offline'),
            'precache' => array_values(array_filter([route('admin.pwa.offline'), AppIcons::url(192)])),
        ])->render();

        return response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => parse_url($this->scope(), PHP_URL_PATH) ?: '/admin',
        ]);
    }

    public function offline()
    {
        return view('admin.pwa.offline', ['setting' => Setting::where('status', '1')->first()]);
    }

    protected function scope(): string
    {
        return rtrim(url('admin'), '/');
    }
}
