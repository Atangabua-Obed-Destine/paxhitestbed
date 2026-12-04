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

echo "\n=== \"Login as student\" across the two addresses ===\n";
$cookieJar = [];
$visit = function (string $url) use ($kernel, &$cookieJar) {
    $r = Illuminate\Http\Request::create($url, 'GET', [], $cookieJar);
    $res = $kernel->handle($r);
    $kernel->terminate($r, $res);
    foreach ($res->headers->getCookies() as $c) { $cookieJar[$c->getName()] = $c->getValue(); }
    return [$res->getStatusCode(), (string) $res->headers->get('Location')];
};
$admin = App\User::where('is_admin', 1)->where('status', '1')->first();
$student = App\Models\Student::where('status', '1')->whereHas('studentEnrolls')->first();
if ($admin && $student && $admin->can('student-edit')) {
    Illuminate\Support\Facades\Auth::guard('web')->login($admin);
    $go = $visit('https://staff.paxhi.org/admin/admission/student/' . $student->id . '/impersonate');
    $handed = $go[0] === 302 && preg_match('#^https://student\.paxhi\.org/student/impersonate/[A-Za-z0-9]{48}$#', $go[1]);
    check('impersonating from the staff address hands over to the student address', (bool) $handed, $go[1]);
    Illuminate\Support\Facades\Auth::guard('web')->logout();
    $cookieJar = [];
    $in = $visit($go[1]);
    check('the student address signs the admin in as the student', $in[0] === 302 && $in[1] === 'https://student.paxhi.org' . parse_url(route('student.dashboard.index'), PHP_URL_PATH)
        && (int) Illuminate\Support\Facades\Auth::guard('student')->id() === (int) $student->id, $in[1]);
    check('with the impersonation banner\'s marker set', (int) app('session.store')->get('impersonate_admin_id') === (int) $admin->id);
    $leave = $visit('https://student.paxhi.org/student/leave-impersonation');
    check('leaving goes back to the student list on the staff address', $leave[1] === 'https://staff.paxhi.org/admin/admission/student', $leave[1]);
    Illuminate\Support\Facades\Auth::guard('student')->logout();
    $cookieJar = [];
    $again = $visit($go[1]);
    check('the pass works only once', str_contains($again[1], '/student/login') && !Illuminate\Support\Facades\Auth::guard('student')->check(), $again[1]);
    $token = App\Support\PortalHandoff::issue((int) $admin->id, (int) $student->id);
    Illuminate\Support\Facades\Cache::forget('portal-handoff:' . hash('sha256', $token));
    $cookieJar = [];
    check('an expired pass signs nobody in', str_contains($visit('https://student.paxhi.org/student/impersonate/' . $token)[1], '/student/login'));
} else {
    echo "  SKIP  no admin with student-edit, or no student\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
