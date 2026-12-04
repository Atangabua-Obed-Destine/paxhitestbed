<?php
/**
 * Each portal on its own address (config/portals.php, App\Http\Middleware\PortalHosts):
 * student.paxhi.org for students, staff.paxhi.org for staff, so each installs
 * as an app of its own. Page visits move; posts, background requests,
 * payment returns, the public site and verification pages do not.
 *
 *   php scripts/portal_hosts_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$hit = function (string $url, string $method = 'GET', array $headers = []) use ($kernel) {
    $server = [];
    foreach ($headers as $k => $v) { $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v; }
    $r = Illuminate\Http\Request::create($url, $method, [], [], [], $server);
    $res = $kernel->handle($r);
    $kernel->terminate($r, $res);
    return [$res->getStatusCode(), (string) $res->headers->get('Location'), $res];
};
$moved = fn (array $r, string $to) => $r[0] === 302 && $r[1] === $to;

echo "\n=== switched off (no hosts set): nothing moves ===\n";
config(['portals.student_host' => null, 'portals.staff_host' => null]);
check('paxhi.org/student/login is served where it is', $hit('https://paxhi.org/student/login')[0] === 200);
check('paxhi.org/admin/login too', $hit('https://paxhi.org/admin/login')[0] === 200);

config(['portals.student_host' => 'student.paxhi.org', 'portals.staff_host' => 'staff.paxhi.org']);
echo "\n=== the portals' own addresses ===\n";
check('student.paxhi.org opens the student login', $moved($hit('https://student.paxhi.org/'), 'https://student.paxhi.org/student/login'));
check('staff.paxhi.org opens the staff login', $moved($hit('https://staff.paxhi.org/'), 'https://staff.paxhi.org/admin/login'));
check('the student login is served at student.paxhi.org', $hit('https://student.paxhi.org/student/login')[0] === 200);
check('the staff login is served at staff.paxhi.org', $hit('https://staff.paxhi.org/admin/login')[0] === 200);

echo "\n=== old links move to the right address, query kept ===\n";
check('paxhi.org/student/... goes to student.paxhi.org', $moved($hit('https://paxhi.org/student/login?next=fees'), 'https://student.paxhi.org/student/login?next=fees'));
check('paxhi.org/admin/... goes to staff.paxhi.org', $moved($hit('https://paxhi.org/admin/transcript/marksheet?program=4'), 'https://staff.paxhi.org/admin/transcript/marksheet?program=4'));
check('a staff page asked for on the student address goes to staff', $moved($hit('https://student.paxhi.org/admin/login'), 'https://staff.paxhi.org/admin/login'));
check('a student page asked for on the staff address goes to students', $moved($hit('https://staff.paxhi.org/student/login'), 'https://student.paxhi.org/student/login'));

echo "\n=== what must not move ===\n";
$post = $hit('https://paxhi.org/admin/login', 'POST');
check('a form post is never redirected to another address', !str_contains($post[1], 'staff.paxhi.org'), $post[0] . ' ' . $post[1]);
$ajax = $hit('https://paxhi.org/admin/login', 'GET', ['X-Requested-With' => 'XMLHttpRequest']);
check('a background (AJAX) request is not redirected', !str_contains($ajax[1], 'staff.paxhi.org'));
check('payment returns stay put', !str_contains($hit('https://paxhi.org/payment/fapshi/return/1')[1], 'paxhi.org/payment'));
check('the public website stays put', $hit('https://paxhi.org/')[0] === 200);
check('transcript verification stays put', !str_contains($hit('https://paxhi.org/verify-transcript/TRN-NOPE')[1], '.paxhi.org'));

echo "\n=== the two apps ===\n";
$sm = json_decode($hit('https://student.paxhi.org/student/manifest.webmanifest')[2]->getContent(), true);
$am = json_decode($hit('https://staff.paxhi.org/admin/manifest.webmanifest')[2]->getContent(), true);
check('the student app belongs to student.paxhi.org', ($sm['scope'] ?? '') === 'https://student.paxhi.org/student/' && str_starts_with($sm['start_url'] ?? '', 'https://student.paxhi.org/'), json_encode($sm['scope'] ?? null));
check('the staff app belongs to staff.paxhi.org', ($am['scope'] ?? '') === 'https://staff.paxhi.org/admin/' && ($am['start_url'] ?? '') === 'https://staff.paxhi.org/admin/login', json_encode($am['scope'] ?? null));
check('they have different names', str_ends_with($sm['short_name'] ?? '', 'Student') && str_ends_with($am['short_name'] ?? '', 'Staff'), ($sm['short_name'] ?? '') . ' / ' . ($am['short_name'] ?? ''));
$sw = $hit('https://staff.paxhi.org/admin/sw.js');
check('the staff app has its own worker, limited to /admin/', $sw[0] === 200 && $sw[2]->headers->get('Service-Worker-Allowed') === '/admin/');
check('which never caches a page', !str_contains($sw[2]->getContent(), "request.mode === 'navigate') {\n    event.respondWith(caches"));
check('the staff login offers the install', str_contains($hit('https://staff.paxhi.org/admin/login')[2]->getContent(), 'admin/manifest.webmanifest'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
