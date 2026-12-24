<?php

/**
 * Only a Super Admin touches a Super Admin's account, and nobody adds a right they do not have.
 * Sends the real requests, then rolls everything back.
 * Run on a testbed: php scripts/protected_account_test.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$kernel->bootstrap();

use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

config(['session.driver' => 'array', 'mail.default' => 'array', 'cache.default' => 'array', 'permission.cache.store' => 'array']);
app()->forgetInstance(Spatie\Permission\PermissionRegistrar::class);
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$host = parse_url((string) config('app.url'));
$base = ($host['scheme'] ?? 'http') . '://' . (getenv('H') ?: ($host['host'] ?? 'localhost'));

$ok = 0; $bad = 0;
$check = function (string $what, bool $pass, string $why = '') use (&$ok, &$bad) { $pass ? $ok++ : $bad++; echo $pass ? '  ok   ' : '  FAIL ', $what, $pass || $why === '' ? '' : "\n         " . $why, "\n"; };
$send = function (User $as, string $method, string $url, array $data = []) use ($kernel, $base) {
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    auth()->guard('web')->setUser(User::find($as->id));
    app('session')->forget(['refused', 'errors']);

    return $kernel->handle(Request::create($base . parse_url($url, PHP_URL_PATH), $method, $data));
};
$row = fn (User $u) => (array) DB::table('users')->where('id', $u->id)->first(['email', 'password', 'password_text', 'status', 'login', 'blocked_at', 'two_factor_enabled', 'phone']);
$form = fn (User $u) => ['staff_id' => $u->staff_id, 'first_name' => $u->first_name, 'last_name' => $u->last_name, 'email' => $u->email,
    'department' => $u->department_id ?: 1, 'designation' => $u->designation_id ?: 1, 'gender' => $u->gender ?: 1, 'dob' => $u->dob ?: '1990-01-01',
    'phone' => $u->phone ?: '600000000', 'contract_type' => $u->contract_type ?: 1, 'work_shift' => $u->work_shift, 'basic_salary' => $u->basic_salary ?: 0,
    'salary_type' => $u->salary_type ?: 1, 'roles' => $u->roles->pluck('id')->all()];

DB::beginTransaction();
try {
    $boss = User::where('is_admin', 1)->where('status', 1)->firstOrFail();
    $plain = User::where('is_admin', '!=', 1)->where('status', 1)->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Super Admin']))->take(3)->get();
    [$hr, $other, $adminUser] = [$plain[0], $plain[1], $plain[2]];

    // Somebody with every staff and security right, and a few others; not a Super Admin.
    $role = Role::create(['name' => 'Account test HR', 'slug' => 'account-test-hr']);
    $rights = Permission::where(fn ($q) => $q->where('name', 'like', 'user-%')->orWhere('name', 'like', 'role-%')->orWhere('name', 'like', 'security-%')->orWhere('name', 'subject-view'))->get();
    $role->syncPermissions($rights);
    $hr->roles()->sync([$role->id]);
    $second = User::where('is_admin', 1)->where('id', '!=', $boss->id)->first();
    $adminRole = Role::firstOrCreate(['name' => 'Admin'], ['slug' => 'admin']);
    $lecturer = Role::where('name', 'Lecturer')->firstOrFail();
    $adminUser->roles()->sync([$adminRole->id, $lecturer->id]);

    echo "A Super Admin's account, by somebody with every staff right\n";
    $was = $row($boss);
    $same = fn () => $row($boss) == $was;
    $send($hr, 'POST', route('admin.user-password-change'), ['staff_id' => $boss->id, 'password' => 'TakenOver1!', 'password_confirmation' => 'TakenOver1!']);
    $check('the password stays, with the reason given', $same() && str_contains((string) app('session')->get('refused'), 'Super Admin'));
    $send($hr, 'PUT', route('admin.user.update', $boss->id), ['email' => 'mine@example.test'] + $form($boss));
    $check('the e-mail stays', $same());
    $page = $send($hr, 'GET', route('admin.user.edit', $boss->id));
    $check('the form does not open', $page->isRedirect());
    $send($hr, 'GET', route('admin.user.status', $boss->id));
    $check('it cannot be switched off', $same());
    $send($hr, 'DELETE', route('admin.user.destroy', $boss->id));
    $check('nor deleted', User::whereKey($boss->id)->exists() && $boss->roles()->count() > 0);
    $r = $send($hr, 'POST', route('admin.security.users.block'), ['user_type' => 'user', 'user_id' => $boss->id, 'block_reason' => 'test']);
    $check('nor blocked', $same() && $r->getStatusCode() === 422, (string) $r->getStatusCode());
    DB::table('users')->where('id', $boss->id)->update(['two_factor_enabled' => 1]);
    $r = $send($hr, 'POST', route('admin.security.users.toggle-2fa'), ['user_type' => 'user', 'user_id' => $boss->id, 'enabled' => 0]);
    $check('its second step cannot be switched off', $r->getStatusCode() === 422 && (int) $row($boss)['two_factor_enabled'] === 1);
    DB::table('users')->where('id', $boss->id)->update(['blocked_at' => now()]);
    $r = $send($hr, 'POST', route('admin.security.users.unblock'), ['user_type' => 'user', 'user_id' => $boss->id]);
    $check('but it can be unblocked, so the only Super Admin is never shut out', $r->getStatusCode() === 200 && $row($boss)['blocked_at'] === null, (string) $r->getStatusCode());

    echo "An Admin's account\n";
    $was2 = $row($adminUser);
    $send($hr, 'POST', route('admin.user-password-change'), ['staff_id' => $adminUser->id, 'password' => 'TakenOver1!', 'password_confirmation' => 'TakenOver1!']);
    $check('its password stays too', $row($adminUser) == $was2);
    $send($hr, 'PUT', route('admin.user.update', $adminUser->id), ['email' => 'mine@example.test'] + $form($adminUser->fresh()));
    $check('its e-mail stays', $row($adminUser) == $was2 && str_contains((string) app('session')->get('refused'), 'Admin'));
    $send($hr, 'GET', route('admin.user.status', $adminUser->id));
    $check('it cannot be switched off', $row($adminUser) == $was2);
    $send($hr, 'PUT', route('admin.user.update', $adminUser->id), ['phone' => '677000222', 'roles' => [$lecturer->id]] + $form($adminUser->fresh()));
    $check('but its phone can still be corrected, and it stays an Admin', $row($adminUser)['phone'] === '677000222' && $adminUser->fresh()->hasRole('Admin'), $row($adminUser)['phone']);
    $list = (string) $send($hr, 'GET', route('admin.user.index'))->getContent();
    $check('the staff list opens', str_contains($list, 'data-bs-target') || str_contains($list, $title = 'staff'));
    $send($boss, 'POST', route('admin.user-password-change'), ['staff_id' => $adminUser->id, 'password' => 'ByTheBoss1!', 'password_confirmation' => 'ByTheBoss1!']);
    $check('a Super Admin changes it', $row($adminUser)['password'] !== $was2['password']);

    echo "Ordinary staff\n";
    $was3 = $row($other);
    $send($hr, 'POST', route('admin.user-password-change'), ['staff_id' => $other->id, 'password' => 'Forgotten1!', 'password_confirmation' => 'Forgotten1!']);
    $check('a forgotten password is still reset', $row($other)['password'] !== $was3['password']);
    $send($hr, 'PUT', route('admin.user.update', $other->id), ['phone' => '677000111'] + $form($other));
    $check('and the record still edited', $row($other)['phone'] === '677000111');
    // the edit page declares a helper function, so one run can draw it only once
    $h = (string) $send($hr, 'GET', route('admin.user.edit', $adminUser->id))->getContent();
    $check('the form of an Admin opens with the e-mail closed', preg_match('/name="email"[^>]*readonly/', $h) === 1 && str_contains($h, 'only an Admin or a Super Admin can change its e-mail'));
    $send($hr, 'GET', route('admin.user.status', $hr->id));
    $check('nobody switches off their own account', (int) $row($hr)['status'] === 1);

    echo "Rights on a role\n";
    $target = Role::create(['name' => 'Account test clerk', 'slug' => 'account-test-clerk']);
    $mine = $rights->firstWhere('name', 'subject-view')->id;
    $notMine = Permission::where('name', 'payroll-action')->value('id');
    $had = fn () => DB::table('role_has_permissions')->where('role_id', $target->id)->orderBy('permission_id')->pluck('permission_id')->map(fn ($i) => (int) $i)->all();
    $send($hr, 'PUT', route('admin.role.update', $target->id), ['name' => $target->name, 'rights' => "$mine"]);
    $check('one of their own is added', $had() === [(int) $mine]);
    $send($hr, 'PUT', route('admin.role.update', $target->id), ['name' => $target->name, 'rights' => "$mine,$notMine"]);
    $errors = app('session')->get('errors');
    $check('one they do not have is refused, by name', $had() === [(int) $mine] && $errors && str_contains($errors->first('name'), 'do not have yourself'), $errors ? $errors->first('name') : 'no error');
    if ($errors) { echo '         ', $errors->first('name'), "\n"; }
    DB::table('role_has_permissions')->insert(['role_id' => $target->id, 'permission_id' => $notMine]);
    $send($hr, 'PUT', route('admin.role.update', $target->id), ['name' => 'Account test clerk 2', 'rights' => "$mine,$notMine"]);
    $check('one the role already had stays, and the rest saves', in_array((int) $notMine, $had(), true) && $target->fresh()->name === 'Account test clerk 2');
    $send($hr, 'PUT', route('admin.role.update', $target->id), ['name' => 'Account test clerk 2', 'rights' => "$mine"]);
    $check('and can be taken away', $had() === [(int) $mine]);
    $send($hr, 'POST', route('admin.role.store'), ['name' => 'Account test all', 'rights' => Permission::pluck('id')->implode(',')]);
    $check('a new role with every right is not made', !Role::where('name', 'Account test all')->exists());
    $h = (string) $send($hr, 'GET', route('admin.role.edit', $target->id))->getContent();
    $check('the page greys out what they may not add, and says so', str_contains($h, 'only the rights you have yourself') && preg_match('/data-ids="[^"]*\b' . $notMine . '\b[^"]*"[^>]*disabled/', $h) === 1);
    $h = (string) $send($hr, 'GET', route('admin.role.create') . '?from=' . $adminRole->id)->getContent();
    $check('the page to make a role opens', str_contains($h, 'roleForm'));
    $send($boss, 'PUT', route('admin.role.update', $target->id), ['name' => 'Account test clerk 2', 'rights' => "$mine,$notMine"]);
    $check('a Super Admin adds any right', in_array((int) $notMine, $had(), true));
} finally {
    DB::rollBack();
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
}

echo "\n$ok ok, $bad failed\n";
exit($bad ? 1 : 0);
