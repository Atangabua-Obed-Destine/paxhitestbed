<?php

/**
 * Nobody sets their own roles, the rights of a role they hold, or their own pay,
 * except a Super Admin.
 * Sends the real staff form and rate card forms, then rolls everything back.
 * Run on a testbed: php scripts/own_record_test.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$kernel->bootstrap();

use App\Models\HourlyRate;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

config(['session.driver' => 'array', 'mail.default' => 'array']);
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$host = parse_url((string) config('app.url'));
$base = ($host['scheme'] ?? 'http') . '://' . (getenv('H') ?: ($host['host'] ?? 'localhost'));

$ok = 0; $bad = 0;
$check = function (string $what, bool $pass) use (&$ok, &$bad) { $pass ? $ok++ : $bad++; echo $pass ? '  ok   ' : '  FAIL ', $what, "\n"; };
$send = function (User $as, string $method, string $url, array $data = []) use ($kernel, $base) {
    auth()->guard('web')->setUser(User::find($as->id));
    return $kernel->handle(Request::create($base . parse_url($url, PHP_URL_PATH), $method, $data));
};
$form = fn (User $u) => ['staff_id' => $u->staff_id, 'first_name' => $u->first_name, 'last_name' => $u->last_name, 'email' => $u->email,
    'department' => $u->department_id ?: 1, 'designation' => $u->designation_id ?: 1, 'gender' => $u->gender ?: 1, 'dob' => $u->dob ?: '1990-01-01',
    'phone' => $u->phone ?: '600000000', 'contract_type' => $u->contract_type ?: 1, 'work_shift' => $u->work_shift];
$state = fn (User $u) => [DB::table('users')->where('id', $u->id)->value('basic_salary'), (int) DB::table('users')->where('id', $u->id)->value('salary_type'),
    DB::table('model_has_roles')->where('model_id', $u->id)->orderBy('role_id')->pluck('role_id')->all()];

DB::beginTransaction();
try {
    $staff = User::where('status', '1')->get();
    $me = $staff->first(fn ($u) => !$u->is_admin && !$u->hasRole('Super Admin') && $u->can('user-edit') && $u->can('payroll-setting'));
    $boss = $staff->first(fn ($u) => $u->hasRole('Super Admin'));
    $other = $staff->first(fn ($u) => !$u->is_admin && $u->id !== $me->id && $u->roles->pluck('name')->all() === ['Lecturer']);
    $new = Role::where('name', 'Accountant')->value('id');
    $mine = $me->roles->pluck('id')->all();
    $update = fn (User $u) => route('admin.user.update', $u->id);
    $phone = fn (User $u) => DB::table('users')->where('id', $u->id)->value('phone');

    echo "Own record\n";
    $page = $send($me, 'GET', route('admin.user.edit', $me->id));
    $h = $page->getContent();
    $check('the form opens', $page->getStatusCode() === 200);
    foreach (['role', 'salary_type', 'basic_salary'] as $f) {
        $check("$f cannot be typed in", (bool) preg_match('/<(select|input)[^>]*id="' . $f . '"[^>]*\sdisabled/', $h));
    }
    $was = $state($me);
    $send($me, 'PUT', $update($me), ['phone' => '611111111'] + $form($me));
    $check('the rest of the record saves', $phone($me) === '611111111');
    $check('and roles and pay stay', $state($me) == $was);
    $send($me, 'PUT', $update($me), ['phone' => '622222222', 'roles' => $mine, 'basic_salary' => $was[0], 'salary_type' => $was[1]] + $form($me));
    $check('a form opened before the rule, nothing changed on it, saves', $phone($me) === '622222222' && $state($me) == $was);
    foreach (['a role' => ['roles' => array_merge($mine, [$new])], 'the salary' => ['basic_salary' => $was[0] + 50000], 'the salary type' => ['salary_type' => $was[1] === 1 ? 2 : 1]] as $what => $post) {
        $send($me, 'PUT', $update($me), $post + ['phone' => '633333333'] + $form($me));
        $check("changing $what by hand is refused, nothing saved", $state($me) == $was && $phone($me) === '622222222');
    }

    echo "Somebody else's record\n";
    // the edit page declares a helper function, so one run can draw it only once
    auth()->guard('web')->setUser(User::find($me->id));
    $check('nothing is closed on it', !App\Support\OwnRecord::locked($other->id));
    $send($me, 'PUT', $update($other), ['roles' => [$new], 'basic_salary' => 123456, 'salary_type' => 1] + $form($other));
    $check('roles and pay are saved', $state($other) == [123456, 1, [$new]]);

    echo "Super Admin\n";
    auth()->guard('web')->setUser(User::find($boss->id));
    $check('own record is open', !App\Support\OwnRecord::locked($boss->id));
    $send($boss, 'PUT', $update($boss), ['roles' => [$new], 'basic_salary' => 234567, 'salary_type' => 1] + $form($boss));
    $s = $state($boss);
    $check('own pay is saved', (float) $s[0] === 234567.0);
    $check('and the Super Admin role is kept', in_array(Role::where('name', 'Super Admin')->value('id'), $s[2]));
    $send($boss, 'PUT', $update($me), ['roles' => array_merge($mine, [$new]), 'basic_salary' => 345678, 'salary_type' => 1] + $form($me));
    $check('changes the pay and roles of the first person', (float) $state($me)[0] === 345678.0 && in_array($new, $state($me)[2]));

    echo "Hourly rate card\n";
    $n = HourlyRate::count();
    $send($me, 'POST', route('admin.hourly-rate.store'), ['user_id' => $me->id, 'rate' => 9999]);
    $check('a rate for oneself is refused', HourlyRate::count() === $n);
    $send($me, 'POST', route('admin.hourly-rate.store'), ['user_id' => $other->id, 'rate' => 9998]);
    $r = HourlyRate::where('user_id', $other->id)->where('rate', 9998)->first();
    $check('a rate for somebody else is saved', $r !== null);
    $send($me, 'PUT', route('admin.hourly-rate.update', $r->id), ['user_id' => $me->id, 'rate' => 9998]);
    $check('and cannot be moved to oneself', (int) $r->fresh()->user_id === (int) $other->id);
    $send($boss, 'POST', route('admin.hourly-rate.store'), ['user_id' => $me->id, 'rate' => 9997]);
    $r = HourlyRate::where('user_id', $me->id)->where('rate', 9997)->first();
    $check('a Super Admin sets it', $r !== null);
    $send($me, 'PUT', route('admin.hourly-rate.update', $r->id), ['user_id' => $me->id, 'rate' => 19997]);
    $send($me, 'POST', route('admin.hourly-rate.toggle', $r->id));
    $send($me, 'DELETE', route('admin.hourly-rate.destroy', $r->id));
    $r = $r->fresh();
    $check('and the person cannot raise, switch off or delete it', $r && (float) $r->rate === 9997.0 && (int) $r->status === 1);

    echo "Roles\n";
    $ids = fn (Role $r) => DB::table('role_has_permissions')->where('role_id', $r->id)->orderBy('permission_id')->pluck('permission_id')->map(fn ($i) => (int) $i)->all();
    $extra = (int) DB::table('permissions')->where('name', 'payroll-action')->value('id');
    $held = Role::whereIn('id', $mine)->where('name', '!=', 'Super Admin')->get()->first(fn ($r) => !in_array($extra, $ids($r), true));
    $notHeld = Role::whereNotIn('id', $mine)->whereNotIn('name', ['Super Admin'])->get()->first(fn ($r) => !in_array($extra, $ids($r), true));
    $before = $ids($held);
    $page = $send($me, 'GET', route('admin.role.edit', $held->id));
    $check('a role one holds opens to look at only', $page->getStatusCode() === 302 && str_contains((string) $page->headers->get('location'), '/role/' . $held->id) && !str_contains((string) $page->headers->get('location'), 'edit'));
    $send($me, 'PUT', route('admin.role.update', $held->id), ['name' => $held->name, 'rights' => implode(',', array_merge($before, [$extra]))]);
    $check('adding a right to it by hand is refused', $ids($held) === $before);
    $send($me, 'PUT', route('admin.role.update', $held->id), ['name' => $held->name . ' x', 'rights' => implode(',', $before)]);
    $check('renaming it too', Role::find($held->id)->name === $held->name);
    $send($me, 'DELETE', route('admin.role.destroy', $held->id));
    $check('and it is not deleted', Role::find($held->id) !== null);
    $check('a role one does not hold still opens to change', $send($me, 'GET', route('admin.role.edit', $notHeld->id))->getStatusCode() === 200);
    $send($me, 'PUT', route('admin.role.update', $notHeld->id), ['name' => $notHeld->name, 'rights' => implode(',', array_merge($ids($notHeld), [$extra]))]);
    $check('and saves', in_array($extra, $ids($notHeld), true));
    $send($boss, 'PUT', route('admin.role.update', $held->id), ['name' => $held->name, 'rights' => implode(',', array_merge($before, [$extra]))]);
    $check('a Super Admin changes the role the person holds', in_array($extra, $ids($held), true));
} finally {
    DB::rollBack();
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
