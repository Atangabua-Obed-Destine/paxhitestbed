<?php

/**
 * Roles and permissions: every right has one place and a name, saving a role
 * keeps what it must, and the guards hold. Rolled back, safe anywhere:
 * php scripts/rights_catalogue_test.php [look]
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AuditLog;
use App\Support\RightsCatalogue;
use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

config(['session.driver' => 'array', 'cache.default' => 'array', 'permission.cache.store' => 'array']);
app()->forgetInstance(Spatie\Permission\PermissionRegistrar::class);
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed')) { $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host); }

$ok = 0; $bad = 0;
$check = function (string $what, bool $yes) use (&$ok, &$bad) { $yes ? $ok++ : $bad++; if (!$yes) { echo "FAIL  $what\n"; } };

// ── The catalogue ──
$areas = RightsCatalogue::areas();
$placed = $areas->pluck('ids')->flatten();
$all = Permission::pluck('name', 'id');
$new = $areas->firstWhere('key', 'new');
$check('every right has a place' . ($new ? ': ' . implode(', ', array_map(fn ($a) => $all[$a['ids'][0]], $new['items'][0]['also'])) : ''), $new === null);
$check('no right is in two places', $placed->count() === $placed->unique()->count());
$check('placed and unused make up all ' . $all->count(), $placed->merge(RightsCatalogue::unusedIds())->sort()->values()->all() === $all->keys()->sort()->values()->all());
$check('every right shown has a name', count(RightsCatalogue::names()) === $placed->count());
foreach ($areas as $a) {
    $labels = array_column($a['items'], 'label');
    $check("{$a['label']}: no subject twice", count($labels) === count(array_unique($labels)));
}

// Is what is called unused really unused?
$code = '';
foreach (['app', 'resources/views', 'routes'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php' && $f->getFilename() !== 'RightsCatalogue.php') { $code .= file_get_contents($f->getPathname()) . "\n"; }
    }
}
foreach (RightsCatalogue::UNUSED as $name) {
    $check("$name is still unused", !preg_match('/[\'"|,:]' . preg_quote($name, '/') . '[\'"|,]/', $code));
}

// ── The screens ──
DB::beginTransaction();
$send = function (User $user, string $method, string $path, array $data = []) use ($app, $http, $host) {
    Auth::forgetGuards();
    Auth::guard('web')->setUser(User::find($user->id));
    $app->instance('middleware.disable', false);
    $request = Illuminate\Http\Request::create('https://' . $host . '/admin/setting/role' . $path, $method, $data, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']);
    $session = app('session')->driver('array'); $session->start(); $request->setLaravelSession($session);
    if ($method !== 'GET') { $request->request->set('_token', $session->token()); $request->cookies->set(config('session.cookie'), $session->getId()); }

    return $http->handle($request);
};
$admin = User::where('is_admin', 1)->where('status', '1')->first();
$idsOf = fn ($id) => DB::table('role_has_permissions')->where('role_id', $id)->orderBy('permission_id')->pluck('permission_id')->map(fn ($x) => (int) $x)->all();
$print = fn (array $ids) => md5(implode(',', $ids));
$super = Role::where('name', 'Super Admin')->first();

$check('the list opens', $send($admin, 'GET', '')->getStatusCode() === 200);
$check('a new role opens', $send($admin, 'GET', '/create')->getStatusCode() === 200);
$check('a copy opens', $send($admin, 'GET', '/create?from=' . $super->id)->getStatusCode() === 200);
foreach (Role::all() as $role) {
    $r = $send($admin, 'GET', "/{$role->id}");
    $check("{$role->name} opens to see", $r->getStatusCode() === 200);
    $r = $send($admin, 'GET', "/{$role->id}/edit");
    $check("{$role->name} opens to change", $r->getStatusCode() === ($role->id === $super->id ? 302 : 200));
}

// On a live site: look, and leave the saving to the testbed.
if (in_array('look', $argv ?? [], true)) { DB::rollBack(); echo "\n$ok passed, $bad failed (looked only)\n"; exit($bad ? 1 : 0); }

app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class { public function handle($r, $n) { return $n($r); } });

$unused = RightsCatalogue::unusedIds();
$some = $placed->take(5)->all();
$r = $send($admin, 'POST', '', ['name' => 'Zz Trial Role', 'rights' => implode(',', $some)]);
$made = Role::where('name', 'Zz Trial Role')->first();
$check('a role is created (' . $r->getStatusCode() . ')', (bool) $made);
if ($made) {
    sort($some);
    $check('with the rights ticked', $idsOf($made->id) === $some);

    DB::table('role_has_permissions')->insert(['role_id' => $made->id, 'permission_id' => $unused[0]]);
    $before = $idsOf($made->id);
    $send($admin, 'PUT', "/{$made->id}", ['name' => 'Zz Trial Role', 'seen' => $print($before), 'rights' => implode(',', array_slice($some, 1))]);
    $want = array_merge(array_slice($some, 1), [$unused[0]]); sort($want);
    $check('a right is taken off, and the one no page shows is kept', $idsOf($made->id) === $want);
    $log = AuditLog::where('auditable_type', Role::class)->where('auditable_id', $made->id)->latest('id')->first();
    $check('the audit trail says so', $log && $log->user_id == $admin->id && count($log->old_values['rights removed'] ?? []) === 1);

    $send($admin, 'PUT', "/{$made->id}", ['name' => 'Zz Trial Role', 'seen' => $print($before), 'rights' => '']);
    $check('a page opened before somebody else saved changes nothing', $idsOf($made->id) === $want);

    $other = Role::where('id', '!=', $made->id)->value('name');
    $keep = implode(',', array_slice($some, 0, 2));
    $send($admin, 'PUT', "/{$made->id}", ['name' => $other, 'about' => $made->id, 'seen' => $print($want), 'rights' => $keep]);
    $check('a refused name keeps the ticks', str_contains($send($admin, 'GET', "/{$made->id}/edit")->getContent(), 'name="rights" value="' . $keep . '"'));
    $send($admin, 'PUT', "/{$made->id}", ['name' => $other, 'about' => $made->id, 'seen' => $print($want), 'rights' => $keep]);
    $check('and never on another role', !str_contains($send($admin, 'GET', '/' . Role::where('name', 'Admin')->value('id') . '/edit')->getContent(), 'name="rights" value="' . $keep . '"'));
    $check('two roles cannot have one name', Role::find($made->id)->name === 'Zz Trial Role' && $idsOf($made->id) === $want);

    $send($admin, 'PUT', "/{$made->id}", ['name' => 'Zz Renamed', 'seen' => $print($want), 'rights' => '']);
    $check('a role can be renamed and left without rights', Role::find($made->id)->name === 'Zz Renamed' && $idsOf($made->id) === [$unused[0]]);

    $person = User::where('status', '1')->where('is_admin', 0)->first();
    DB::table('model_has_roles')->insert(['role_id' => $made->id, 'model_type' => User::class, 'model_id' => $person->id]);
    $send($admin, 'DELETE', "/{$made->id}");
    $check('a role somebody has is not deleted', (bool) Role::find($made->id));
    DB::table('model_has_roles')->where('role_id', $made->id)->delete();
    $send($admin, 'DELETE', "/{$made->id}");
    $check('a role nobody has is deleted', !Role::find($made->id));
}

$n = count($idsOf($super->id));
$check('Super Admin cannot be changed', $send($admin, 'PUT', "/{$super->id}", ['name' => 'Super Admin', 'rights' => ''])->getStatusCode() === 403 && count($idsOf($super->id)) === $n);
$send($admin, 'DELETE', "/{$super->id}");
$check('Super Admin cannot be deleted', (bool) Role::find($super->id));
if ($hod = Role::where('name', 'HOD')->first()) {
    $had = $idsOf($hod->id);
    $send($admin, 'PUT', "/{$hod->id}", ['name' => 'Heads', 'seen' => $print($had), 'rights' => '']);
    $check('HOD keeps its name and its rights', Role::find($hod->id)->name === 'HOD' && $idsOf($hod->id) === $had);
}

// Saving a role exactly as it stands must not move a single right.
foreach (Role::where('name', '!=', 'Super Admin')->get() as $role) {
    $had = $idsOf($role->id);
    $html = $send($admin, 'GET', "/{$role->id}/edit")->getContent();
    preg_match('/name="rights" value="([^"]*)"/', $html, $m);
    preg_match('/name="seen" value="([^"]*)"/', $html, $s);
    $send($admin, 'PUT', "/{$role->id}", ['name' => $role->name, 'seen' => $s[1] ?? '', 'rights' => $m[1] ?? '']);
    $check("{$role->name}: opened and saved, nothing changes", $idsOf($role->id) === $had);
}

// Somebody without the right stays out.
$none = User::where('status', '1')->where('is_admin', 0)->get()->first(fn ($u) => !$u->canAny(['role-view', 'role-create', 'role-edit', 'role-delete']));
if ($none) {
    $check('without the right: no list', $send($none, 'GET', '')->getStatusCode() === 403);
    $check('without the right: no change', $send($none, 'PUT', '/' . ($hod->id ?? $super->id), ['name' => 'HOD', 'rights' => ''])->getStatusCode() === 403);
}

// Somebody who may only look: everything is shown, nothing can be pressed.
if ($none) {
    $look = Role::create(['name' => 'Zz Looker', 'slug' => 'zz-looker']);
    $look->givePermissionTo('role-view');
    DB::table('model_has_roles')->insert(['role_id' => $look->id, 'model_type' => User::class, 'model_id' => $none->id]);
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $list = $send($none, 'GET', '');
    $check('may look: the list opens', $list->getStatusCode() === 200);
    $check('may look: no new, copy or delete', !str_contains($list->getContent(), 'role/create') && !str_contains($list->getContent(), 'is-del'));
    $page = $send($none, 'GET', "/{$look->id}");
    $check('may look: a role opens', $page->getStatusCode() === 200);
    $check('may look: nothing to save', !str_contains($page->getContent(), 'roleBar') && !str_contains($page->getContent(), 'data-quick'));
    $check('may look: cannot change', $send($none, 'GET', "/{$look->id}/edit")->getStatusCode() === 403 && $send($none, 'DELETE', "/{$look->id}")->getStatusCode() === 403);
}

DB::rollBack();
app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
