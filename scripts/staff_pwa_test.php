<?php
/**
 * Installing the staff portal as an app.
 *
 * Nothing here writes to the database. The browser's side (that it accepts the
 * app and that the button appears) needs a real browser over HTTPS.
 *
 * Run: php scripts/staff_pwa_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$passed = $failed = 0;
function check(string $what, bool $ok, string $why = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $why ? "\n        " . $why : '') . "\n";
}

app('session.store')->start();
$staffHost = (string) config('portals.staff_host');
$base = $staffHost !== '' ? 'https://' . $staffHost : '';
$fetch = function (string $url) use ($kernel, $base) {
    $request = Illuminate\Http\Request::create($base . $url, 'GET');
    $request->setLaravelSession(app('session.store'));

    return $kernel->handle($request);
};

$manifest = json_decode($fetch('/admin/manifest.webmanifest')->getContent(), true) ?: [];
$scope = $manifest['scope'] ?? '';
$worker = $fetch('/admin/sw.js');
$login = $fetch('/admin/login')->getContent();

echo "\nThe app\n";
check('its name says it is the staff one', str_contains($manifest['short_name'] ?? '', 'Staff'), json_encode($manifest['short_name'] ?? null));
check('it starts inside its own scope', $scope !== '' && str_starts_with($manifest['start_url'] ?? '', $scope));
check('the dashboard, at /admin itself, is inside it', parse_url(route('admin.dashboard.index'), PHP_URL_PATH) === parse_url($scope, PHP_URL_PATH), $scope);
check('the student portal is not', !str_starts_with(route('student.login'), $scope));
check('an installed copy is still recognised', ($manifest['id'] ?? '') === $scope . '/', json_encode($manifest['id'] ?? null));
check('the worker may cover that scope', $worker->headers->get('Service-Worker-Allowed') === parse_url($scope, PHP_URL_PATH), (string) $worker->headers->get('Service-Worker-Allowed'));
check('the worker never keeps a page', !preg_match('/navigate[\s\S]{0,300}cache\.put/', $worker->getContent()));

echo "\nThe icons\n";
$sizes = [];
foreach ($manifest['icons'] ?? [] as $icon) {
    $file = public_path(ltrim((string) parse_url($icon['src'], PHP_URL_PATH), '/'));
    // Under a sub-path locally, the address has the folder in front.
    $file = is_file($file) ? $file : public_path(substr($icon['src'], (int) strpos($icon['src'], '/pwa/') + 1, strcspn(substr($icon['src'], (int) strpos($icon['src'], '/pwa/') + 1), '?')));
    $is = @getimagesize($file);
    check(basename($file) . ' is there, at the size it says', $is && $is[0] . 'x' . $is[1] === $icon['sizes'], $file);
    $sizes[] = $icon['sizes'] . ' ' . $icon['purpose'];
}
check('both sizes and one for round masks', $sizes === ['192x192 any', '512x512 any', '512x512 maskable'], json_encode($sizes));

$old = config('pwa.icons');
foreach (['sahik' => 'pwa/sahik', '' => 'pwa', 'nosuchset' => 'pwa', '../uploads' => 'pwa'] as $set => $folder) {
    config(['pwa.icons' => $set]);
    check('PWA_ICONS="' . $set . '" reads public/' . $folder, App\Support\AppIcons::folder() === $folder && str_contains((string) App\Support\AppIcons::url(192), '/' . $folder . '/icon-192.png'));
}
config(['pwa.icons' => $old]);

echo "\nThe button\n";
check('it is on the login page, hidden until the device can install', (bool) preg_match('/data-app-install hidden[^>]*>\s*<button[^>]*data-app-install-btn/', $login));
check('the login page links the manifest once', substr_count($login, 'rel="manifest"') === 1);
check('an iPhone is told the steps', str_contains($login, 'Add to Home Screen'));
$menu = file_get_contents(resource_path('views/admin/layouts/master.blade.php'));
check('it is in the profile menu', str_contains($menu, 'data-app-install-btn'));
check('the menu page loads the same code', str_contains(file_get_contents(resource_path('views/admin/layouts/common/header_script.blade.php')), "@include('admin.pwa.head')"));

config(['pwa.enabled' => false]);
check('PWA_ENABLED=false takes it all away', !str_contains($fetch('/admin/login')->getContent(), 'beforeinstallprompt')
    && str_contains($fetch('/admin/sw.js')->getContent(), 'self.registration.unregister()'));

echo "\npassed $passed, failed $failed\n";
exit($failed ? 1 : 0);
