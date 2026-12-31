<?php
/**
 * Supplies: stock never below zero, what expires first goes first, requests
 * approved by somebody else and given in parts, deliveries and the draft bill,
 * moves, counts, throwing away, the Excel list, who may open what, and that the
 * accounts are untouched until a bill is approved. Rolled back.
 *
 *   php scripts/supplies_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Equipment\Place;
use App\Models\{Department, ItemSupplier, JournalEntry, StudentEnroll, SupplierBill};
use App\Models\Supply\{Ask, Count, Delivery, Movement, Stock, Supply};
use App\Services\Accounting\{BudgetLineChoices, SupplierPayables};
use App\Services\Activity\StaffActivity;
use App\Services\Equipment\DeskRefusal;
use App\Services\Supply\{SupplyImport, SupplyStore};
use App\Support\PropertyGuide;
use App\User;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\{IOFactory, Spreadsheet};

config(['mail.default' => 'array', 'session.driver' => 'array', 'cache.default' => 'array', 'permission.cache.store' => 'array']);
app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class { public function handle($r, $n) { return $n($r); } });

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; } else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}
function refused(callable $f, string $needle): bool {
    try { $f(); return false; } catch (DeskRefusal $e) { return stripos($e->getMessage(), $needle) !== false ?: (print "        said: {$e->getMessage()}\n") && false; }
}
$http = function ($who, string $method, string $uri, array $data = [], array $files = []) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout();
    app('session.store')->flush(); app('session.store')->start();
    if ($who) { Auth::guard('web')->login($who); }
    $r = Illuminate\Http\Request::create($uri, $method, $data, [], $files);
    $r->headers->set('Accept', 'text/html');
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    ob_start(); $res instanceof Symfony\Component\HttpFoundation\StreamedResponse ? $res->sendContent() : print $res->getContent();
    $body = ob_get_clean();
    $errors = app('session.store')->get('errors');
    return [$res->getStatusCode(), $body, $errors ? implode(' | ', collect($errors->getBags())->flatMap(fn ($b) => $b->all())->all()) : '', (string) $res->headers->get('Location')];
};
$S = '/admin/equipment/supplies';
$made = [];
$journals = JournalEntry::count();

DB::beginTransaction();
try {
    $boss = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    $people = User::where('status', '1')->where('id', '<>', $boss->id)->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->orderBy('id')->limit(5)->get();
    [$keeper, $head, $teacher, $viewer, $nobody] = $people;
    foreach ($people as $p) { $p->syncRoles([]); $p->syncPermissions([]); }
    $keeper->givePermissionTo('supply-store'); $head->givePermissionTo('supply-approve'); $teacher->givePermissionTo('supply-request'); $viewer->givePermissionTo('supply-view');
    $store = app(SupplyStore::class);
    Auth::guard('web')->login($keeper);
    $main = Place::create(['name' => 'ZZ Store', 'kind' => 'store', 'status' => true]);
    $lab = Place::create(['name' => 'ZZ Nursing lab', 'kind' => 'lab', 'status' => true]);
    $dept = Department::first() ?? Department::create(['title' => 'ZZ Dept', 'slug' => 'zz-dept', 'status' => 1]);
    $left = fn (Supply $s, ?Place $p = null) => (float) $s->stocks()->when($p, fn ($q) => $q->where('place_id', $p->id))->sum('quantity');
    $slip = fn () => (string) Str::uuid();

    echo "\n=== the list ===\n";
    [$st, , $err] = $http($keeper, 'POST', $S, ['name' => '  ZZ  Paper ', 'unit' => 'ream', 'least' => 10, 'quantity' => '40', 'place_id' => $main->id, 'last_cost' => 3500]);
    $paper = Supply::where('name', 'ZZ Paper')->first();
    check('a supply is added with what is on the shelf', $st === 302 && $paper && $left($paper, $main) === 40.0 && $paper->movements()->value('kind') === 'opening', $err);
    [, , $err] = $http($keeper, 'POST', $S, ['name' => 'zz paper', 'unit' => 'ream']);
    check('not twice under one name', $err !== '' && Supply::where('name', 'zz paper')->count() === 1);
    [, , $err] = $http($keeper, 'POST', $S, ['name' => 'ZZ Gloves', 'unit' => 'pair', 'expires' => 1, 'quantity' => 5, 'place_id' => $main->id]);
    check('something that expires needs its date, and nothing is half saved', str_contains($err, 'expiry') && !Supply::where('name', 'ZZ Gloves')->exists(), $err);
    $http($keeper, 'POST', $S, ['name' => 'ZZ Gloves', 'unit' => 'pair', 'expires' => 1, 'least' => 5]);
    $gloves = Supply::where('name', 'ZZ Gloves')->first();
    check('quantities as people write them', SupplyStore::quantity('2,5') === 2.5 && SupplyStore::quantity('1,500') === 1500.0 && SupplyStore::quantity('1 500') === 1500.0
        && SupplyStore::quantity('-3') === null && SupplyStore::quantity('0') === null && SupplyStore::quantity('abc') === null && SupplyStore::quantity('1e9') === null && SupplyStore::quantity('0.001') === null);

    echo "\n=== deliveries ===\n";
    $supplier = ItemSupplier::create(['title' => 'ZZ Supplier', 'status' => 1]);
    $soon = today()->addDays(20)->toDateString(); $later = today()->addYear()->toDateString();
    $once = $slip();
    $send = ['once' => $once, 'place_id' => $main->id, 'supplier_id' => $supplier->id, 'received_on' => today()->toDateString(), 'reference' => 'INV-ZZ-9', 'rows' => [
        ['item' => $gloves->id, 'quantity' => 100, 'expiry' => $later, 'cost' => 150], ['item' => $gloves->id, 'quantity' => 30, 'expiry' => $soon, 'cost' => 150], ['item' => $paper->id, 'quantity' => 10, 'cost' => 3600], ['item' => '', 'quantity' => '']]];
    [$st, , $err] = $http($keeper, 'POST', "$S/deliveries", $send);
    $d = Delivery::latest('id')->first();
    check('a delivery goes into stock, each expiry date apart', $st === 302 && $left($gloves) === 130.0 && $gloves->stocks()->count() === 2 && $left($paper) === 50.0 && $d->total() === 55500.0, $err);
    check('the last price is remembered', $paper->fresh()->last_cost === 3600.0);
    [, , $err] = $http($keeper, 'POST', "$S/deliveries", $send);
    check('sent twice, saved once', str_contains($err, 'already') && $left($paper) === 50.0);
    check('an expired pack is not accepted', refused(fn () => $store->receive($main->id, null, today()->toDateString(), [['item' => $gloves->id, 'quantity' => 1, 'expiry' => today()->subDay()->toDateString()]], null, null, $keeper->id), 'already expired'));
    check('a wrong line stops the whole delivery', refused(fn () => $store->receive($main->id, null, today()->toDateString(), [['item' => $paper->id, 'quantity' => 5], ['item' => $gloves->id, 'quantity' => 5]], null, null, $keeper->id), 'expiry') && $left($paper) === 50.0);
    check('nothing went to the accounts', JournalEntry::count() === $journals && SupplierBill::where('supplier_id', $supplier->id)->doesntExist());

    echo "\n=== giving out ===\n";
    $once = $slip();
    $give = ['once' => $once, 'place_id' => $main->id, 'to' => 'department', 'department_id' => $dept->id, 'collected_by' => 'ZZ Person', 'reason' => 'ZZ practical', 'rows' => [['item' => $gloves->id, 'quantity' => 40]]];
    [$st, , $err, $to] = $http($keeper, 'POST', "$S/give", $give);
    check('what expires first goes first', $st === 302 && $gloves->stocks()->where('lot', $soon)->value('quantity') == 0 && $gloves->stocks()->where('lot', $later)->value('quantity') == 90, $err);
    check('the paper to sign opens', str_contains($to, '/slip/') && $http($keeper, 'GET', parse_url($to, PHP_URL_PATH))[0] === 200);
    [, , $err] = $http($keeper, 'POST', "$S/give", $give);
    check('pressed twice, given once', str_contains($err, 'already') && $left($gloves) === 90.0, $err);
    [, , $err] = $http($keeper, 'POST', "$S/give", ['once' => $slip(), 'rows' => [['item' => $paper->id, 'quantity' => 5], ['item' => $gloves->id, 'quantity' => 91]]] + $give);
    check('never more than there is, and then nothing at all', str_contains($err, 'only') && $left($gloves) === 90.0 && $left($paper) === 50.0, $err);
    check('two lines of one supply count together', refused(fn () => $store->give($main->id, ['department', $dept->id], [['item' => $paper->id, 'quantity' => 30], ['item' => $paper->id, 'quantity' => 30]], null, null), 'only 50'));
    check('not from a room that has none', refused(fn () => $store->give($lab->id, ['department', $dept->id], [['item' => $paper->id, 'quantity' => 1]], null, null), 'no ZZ Paper'));
    check('somebody has to receive it', refused(fn () => $store->give($main->id, ['department', 999999999], [['item' => $paper->id, 'quantity' => 1]], null, null), 'who receives'));
    $enrol = StudentEnroll::whereNotNull('matricule')->where('matricule', '<>', '')->whereNotNull('student_id')->first();
    [$st, $body] = $http($keeper, 'GET', "$S/who?code=" . urlencode($enrol->matricule));
    check('a matricule shows the student first', $st === 200 && json_decode($body)->ok && json_decode($body)->name !== '');
    $http($keeper, 'POST', "$S/give", ['once' => $slip(), 'place_id' => $main->id, 'to' => 'student', 'student' => $enrol->matricule, 'rows' => [['item' => $paper->id, 'quantity' => '0.5']]]);
    $m = Movement::where('to_type', 'student')->latest('id')->first();
    check('a student can receive', $m && (int) $m->to_id === (int) $enrol->student_id && $left($paper) === 49.5 && $m->remaining === 49.5);
    [, , $err] = $http($keeper, 'POST', "$S/give", ['once' => $slip(), 'place_id' => $main->id, 'to' => 'student', 'student' => 'ZZ-NOBODY', 'rows' => [['item' => $paper->id, 'quantity' => 1]]]);
    check('an unknown matricule receives nothing', str_contains($err, 'matricule') && $left($paper) === 49.5);
    check('a student with supplies is not erased', collect((new ReflectionMethod(App\Services\DeleteGuard::class, 'studentHolds'))->invoke(app(App\Services\DeleteGuard::class), App\Models\Student::find($enrol->student_id)))->flatten()->contains(fn ($x) => str_contains((string) $x, 'suppl')));

    echo "\n=== brought back ===\n";
    $issue = Movement::where('kind', 'issue')->where('lot', $later)->latest('id')->first();
    check('not more than was given', refused(fn () => $store->bringBack($issue, 11, null), 'At most 10'));
    $store->bringBack($issue, 4, null);
    check('back in the same room, with the same date', $gloves->stocks()->where('lot', $later)->value('quantity') == 94 && $issue->stillOut() === 6.0);
    check('and the rest only once', refused(fn () => $store->bringBack($issue, 7, null), 'At most 6'));

    echo "\n=== requests ===\n";
    $ask = ['once' => $slip(), 'purpose' => 'ZZ class', 'department_id' => $dept->id, 'needed_on' => today()->addDay()->toDateString(), 'rows' => [['item' => $paper->id, 'quantity' => 20], ['item' => $gloves->id, 'quantity' => 10]]];
    [$st, , $err, $to] = $http($teacher, 'POST', "$S/requests", $ask);
    $a = Ask::latest('id')->first();
    check('a teacher asks', $st === 302 && $a->asked_by === $teacher->id && $a->lines->count() === 2 && str_ends_with($to, "/requests/{$a->id}"), $err);
    [$pl, $gl] = [$a->lines[0], $a->lines[1]];
    check('the approver is told, the teacher is not', collect((new StaffActivity())->items($head->fresh()))->contains('key', 'supply_ask') && !collect((new StaffActivity())->items($teacher->fresh()))->contains('key', 'supply_mine'));
    check('nothing is given before the answer', refused(fn () => $store->giveFor($a, $main->id, [$pl->id => 1], null), 'Only an approved'));
    [$st] = $http($teacher, 'POST', "$S/requests/{$a->id}/approve", []);
    check('the teacher cannot approve', $st === 403 && $a->fresh()->state === 'waiting');
    check('nor somebody who approves, for themselves', refused(fn () => $store->approve(Ask::create(['once' => $slip(), 'asked_by' => $head->id, 'purpose' => 'ZZ own', 'state' => 'waiting']), $head, [], null), 'Somebody else'));
    [, , $err] = $http($head, 'POST', "$S/requests/{$a->id}/approve", ['approved' => [$pl->id => 21, $gl->id => 10]]);
    check('not more than was asked', str_contains($err, 'from 0 to 20') && $a->fresh()->state === 'waiting');
    [, , $err] = $http($head, 'POST', "$S/requests/{$a->id}/refuse", ['note' => '']);
    check('a refusal says why', $err !== '' && $a->fresh()->state === 'waiting');
    $http($head, 'POST', "$S/requests/{$a->id}/approve", ['approved' => [$pl->id => 15, $gl->id => 10]]);
    check('approved, for less', $a->fresh()->state === 'approved' && $pl->fresh()->approved === 15.0);
    check('now the teacher is told', collect((new StaffActivity())->items($teacher->fresh()))->contains('key', 'supply_mine') && collect((new StaffActivity())->items($keeper->fresh()))->contains('key', 'supply_give'));
    [$st, , $err] = $http($keeper, 'POST', "$S/requests/{$a->id}/give", ['once' => $slip(), 'place_id' => $main->id, 'give' => [$pl->id => 10, $gl->id => 10], 'collected_by' => 'ZZ T']);
    check('a part is given now', $st === 302 && $a->fresh()->state === 'approved' && $pl->fresh()->given === 10.0 && $left($paper) === 39.5, $err);
    check('not more than is still to give', refused(fn () => $store->giveFor($a, $main->id, [$pl->id => 6], null), 'at most 5'));
    check('nor cancelled any more', refused(fn () => $store->cancel($a, $teacher), 'no longer'));
    $store->giveFor($a, $main->id, [$pl->id => 5], null);
    check('the rest finishes it', $a->fresh()->state === 'given');
    [$st] = $http($viewer, 'GET', "$S/requests/{$a->id}"); $other = Ask::create(['once' => $slip(), 'asked_by' => $keeper->id, 'purpose' => 'ZZ other', 'state' => 'waiting']); [$st2] = $http($teacher, 'GET', "$S/requests/{$other->id}");
    check('a teacher sees only their own', $st === 200 && $st2 === 403);

    echo "\n=== moving ===\n";
    $before = $left($gloves);
    $store->move($main->id, $lab->id, [['item' => $gloves->id, 'quantity' => 20]], null);
    check('from one room to the other, none lost, date kept', $left($gloves, $lab) === 20.0 && $left($gloves) === $before && $gloves->stocks()->where('place_id', $lab->id)->value('lot') === $later);
    check('not into the same room', refused(fn () => $store->move($main->id, $main->id, [['item' => $gloves->id, 'quantity' => 1]], null), 'two different'));

    echo "\n=== counting ===\n";
    $c = $store->startCount($main->id, $keeper->id);
    check('one count of a room at a time', refused(fn () => $store->startCount($main->id, $keeper->id), 'already going on'));
    $lp = $c->lines()->where('supply_item_id', $paper->id)->first(); $lg = $c->lines()->where('supply_item_id', $gloves->id)->first();
    [, $html] = $http($keeper, 'GET', "$S/counts/{$c->id}");
    check('the person counting is not told what to find', !str_contains($html, 'In the system') && !preg_match('/>\s*34\.5\s*</', $html));
    [, , $err] = $http($keeper, 'PUT', "$S/counts/{$c->id}", ['do' => 'send', 'lines' => [$lp->id => ['counted' => 30, 'reason' => 'ZZ wet']]]);
    check('not handed in with empty lines', str_contains($err, 'no number') && $c->fresh()->state === 'counting', $err);
    $chalk = Supply::create(['name' => 'ZZ Chalk', 'unit' => 'box', 'status' => true]);
    $http($keeper, 'PUT', "$S/counts/{$c->id}", ['do' => 'save', 'lines' => [$lp->id => ['counted' => 30, 'reason' => 'ZZ wet'], $lg->id => ['counted' => $left($gloves, $main)]], 'rows' => [['item' => $chalk->id, 'quantity' => 7]]]);
    check('saving changes no stock', $left($paper) === 34.5 && $c->fresh()->lines()->count() === 3 && $lp->fresh()->expected === 34.5);
    $store->give($main->id, ['staff', $teacher->id], [['item' => $paper->id, 'quantity' => 4]], null, null);
    [$st, , $err] = $http($keeper, 'PUT', "$S/counts/{$c->id}", ['do' => 'send', 'lines' => [$lp->id => ['counted' => 30, 'reason' => 'ZZ wet']]]);
    check('handed in', $c->fresh()->state === 'waiting' && $left($paper) === 30.5, $err);
    check('the keeper cannot approve', $http($keeper, 'POST', "$S/counts/{$c->id}/decide", ['answer' => 'yes'])[0] === 403);
    [, $html] = $http($head, 'GET', "$S/counts/{$c->id}");
    check('the approver sees the difference', str_contains($html, '-4.5') && str_contains($html, 'ZZ wet'));
    $http($head, 'POST', "$S/counts/{$c->id}/decide", ['answer' => 'yes']);
    check('approved: only the difference is taken, what was given meanwhile stays given', $c->fresh()->state === 'approved' && $left($paper) === 26.0 && $left($chalk) === 7.0, $left($paper));
    check('not twice', refused(fn () => $store->decideCount($c, $head, true, null), 'already answered'));

    echo "\n=== warnings, expired, thrown away ===\n";
    $http($keeper, 'PUT', "$S/{$paper->id}", ['name' => 'ZZ Paper', 'unit' => 'ream', 'least' => 26, 'status' => 1]);
    check('nearly finished is seen', Supply::low()->whereKey($paper->id)->exists() && Supply::withUsable()->find($paper->id)->isLow() && !Supply::low()->whereKey($chalk->id)->exists());
    $old = today()->subDays(3)->toDateString();
    $bad = Stock::create(['supply_item_id' => $gloves->id, 'place_id' => $lab->id, 'lot' => $old, 'quantity' => 50]);
    check('expired things are counted apart and never given', Stock::expired()->whereKey($bad->id)->exists() && refused(fn () => $store->give($lab->id, ['department', $dept->id], [['item' => $gloves->id, 'quantity' => 21]], null, null), 'only 20'));
    check('the keeper cannot throw away', $http($keeper, 'POST', "$S/stock/{$bad->id}/throw-away", ['quantity' => 50, 'reason' => 'x'])[0] === 403);
    [, , $err] = $http($head, 'POST', "$S/stock/{$bad->id}/throw-away", ['quantity' => 50, 'reason' => '']);
    check('a reason is asked', $err !== '');
    $http($head, 'POST', "$S/stock/{$bad->id}/throw-away", ['quantity' => 50, 'reason' => 'ZZ expired']);
    check('thrown away, with the reason in the book', $bad->fresh()->quantity === 0.0 && Movement::where('kind', 'written_off')->latest('id')->value('reason') === 'ZZ expired');
    [, , $err] = $http($keeper, 'PUT', "$S/{$chalk->id}", ['name' => 'ZZ Chalk', 'unit' => 'box']);
    check('not retired while there is some', $err !== '' && $chalk->fresh()->status);
    $http($keeper, 'DELETE', "$S/{$chalk->id}");
    check('not removed once it has a history', Supply::whereKey($chalk->id)->exists());

    echo "\n=== the bill ===\n";
    $cat = (new BudgetLineChoices())->categories(SupplierPayables::MAPPING_TYPE)->first();
    if ($cat) {
        check('the store keeper cannot make bills', $http($keeper, 'POST', "$S/deliveries/{$d->id}/bill", ['categories' => [$paper->id => $cat['id'], $gloves->id => $cat['id']]])[0] === 403);
        check('every line needs its category', refused(fn () => $store->prepareBill($d, [$paper->id => $cat['id']], $boss->id), 'category') && !$d->fresh()->supplier_bill_id);
        [$st, , $err, $to] = $http($boss, 'POST', "$S/deliveries/{$d->id}/bill", ['categories' => [$paper->id => $cat['id'], $gloves->id => $cat['id']]]);
        $bill = $d->fresh()->bill;
        check('a draft for the exact amount', $bill && $bill->status === 'draft' && (float) $bill->total === 55500.0 && $bill->supplier_reference === 'INV-ZZ-9' && $bill->lines()->count() === 3, $err);
        check('and still nothing in the accounts', JournalEntry::count() === $journals);
        check('one bill for one delivery', refused(fn () => $store->prepareBill($d, [$paper->id => $cat['id'], $gloves->id => $cat['id']], $boss->id), 'already on bill'));
        check('with a bill it is not undone', refused(fn () => $store->undoDelivery($d, $keeper->id, 'x'), 'bill'));
        check('its bill page opens', $http($boss, 'GET', parse_url($to, PHP_URL_PATH))[0] === 200);
        app(SupplierPayables::class)->deleteDraft($bill);
        check('a deleted draft can be made again', $d->fresh()->liveBill() === null);
    } else { echo "  --    no expense category under a budget line here: bill not tested\n"; }
    check('a used delivery is not undone', refused(fn () => $store->undoDelivery($d, $keeper->id, 'x'), 'not enough') && !$d->fresh()->undone_at);
    $d2 = $store->receive($main->id, null, today()->toDateString(), [['item' => $paper->id, 'quantity' => 9]], null, null, $keeper->id);
    [, , $err] = $http($keeper, 'POST', "$S/deliveries/{$d2->id}/undo", ['reason' => 'ZZ twice']);
    check('a wrong one is, completely', $d2->fresh()->undone_at && $left($paper) === 26.0, $err);

    echo "\n=== the Excel list ===\n";
    $sheet = function (array $rows) use (&$made): string {
        $book = new Spreadsheet(); $book->getActiveSheet()->fromArray(array_column(SupplyImport::columns(), 0), null, 'A1');
        foreach ($rows as $n => $row) { foreach (array_keys(SupplyImport::columns()) as $c => $k) { if (isset($row[$k])) { $book->getActiveSheet()->setCellValueExplicitByColumnAndRow($c + 1, $n + 2, (string) $row[$k], 's'); } } }
        $made[] = $f = storage_path('app/zz-supplies-' . uniqid() . '.xlsx'); IOFactory::createWriter($book, 'Xlsx')->save($f); return $f;
    };
    $imp = app(SupplyImport::class);
    $r = $imp->read($sheet([['name' => 'ZZ Soap', 'unit' => 'litre', 'quantity' => 'many', 'place' => 'ZZ Store'], ['name' => 'ZZ Bleach', 'quantity' => 3], ['name' => 'ZZ Paper', 'unit' => 'ream', 'quantity' => 4, 'place' => 'ZZ store'], ['name' => 'ZZ Ink', 'quantity' => 1, 'place' => 'ZZ Store', 'expiry' => '32/01/2027'], ['name' => 'ZZ Soap', 'unit' => 'box']]));
    check('each mistake is named', count($r['problems']) === 5, json_encode($r['problems']));
    check('and nothing can be saved', refused(fn () => $imp->save($r, $keeper->id), 'to correct') && Supply::where('name', 'ZZ Soap')->doesntExist());
    $file = $sheet([['name' => 'ZZ Soap', 'unit' => 'litre', 'quantity' => '12,5', 'place' => 'ZZ Store', 'least' => 3, 'cost' => '1 200'], ['name' => 'ZZ Soap', 'quantity' => 2, 'place' => 'ZZ New room'], ['name' => 'ZZ Reagent', 'quantity' => 6, 'place' => 'ZZ Nursing lab', 'expiry' => today()->addMonths(2)->format('d/m/Y')], ['name' => '=1+1', 'kind' => 'ZZ']]);
    [$st, $html] = $http($keeper, 'POST', "$S/import/check", [], ['file' => new Illuminate\Http\UploadedFile($file, 'list.xlsx', null, null, true)]);
    preg_match('/name="token" value="(\w+)"/', $html, $t);
    check('shown first, not saved', $st === 200 && isset($t[1]) && Supply::where('name', 'ZZ Soap')->doesntExist());
    $http($keeper, 'POST', "$S/import/save", ['token' => $t[1] ?? '']); $http($keeper, 'POST', "$S/import/save", ['token' => $t[1] ?? '']);
    $soap = Supply::where('name', 'ZZ Soap')->first(); $rea = Supply::where('name', 'ZZ Reagent')->first();
    check('then added once: two rooms, a date, a new room', $soap && $left($soap) === 14.5 && $soap->last_cost === 1200.0 && $rea->expires && $left($rea) === 6.0 && Place::where('name', 'ZZ New room')->exists());
    [, $body] = $http($viewer, 'GET', "$S/export?kind=ZZ"); $made[] = $f = storage_path('app/zz-sx-' . uniqid() . '.xlsx'); file_put_contents($f, $body);
    $x = IOFactory::load($f)->getActiveSheet();
    check('out again: a name is never a formula, no prices for a viewer', $x->getCell('A2')->getDataType() === 's' && $x->getHighestColumn() === 'G', $x->getHighestColumn());
    [, $body] = $http($viewer, 'GET', "$S/export?what=history&supply={$paper->id}"); file_put_contents($f, $body);
    check('the history as a file', IOFactory::load($f)->getActiveSheet()->getHighestRow() === Movement::where('supply_item_id', $paper->id)->count() + 1);

    echo "\n=== the book agrees with the shelves ===\n";
    $wrong = 0;
    foreach (Supply::where('name', 'like', 'ZZ%')->where('id', '<>', $gloves->id)->get() as $s) { foreach ($s->stocks as $k) { if (abs($k->quantity - (float) Movement::where(['supply_item_id' => $s->id, 'place_id' => $k->place_id, 'lot' => $k->lot])->sum('change')) > 0.001) { $wrong++; } } }
    check('every stock is the sum of its movements', $wrong === 0, $wrong);
    check('a room with supplies stays', $http($boss, 'DELETE', "/admin/equipment/places/{$main->id}")[0] === 302 && Place::whereKey($main->id)->exists());

    echo "\n=== pages, guides and rights ===\n";
    $c2 = $store->startCount($lab->id, $keeper->id);
    $look = ['', "/{$paper->id}", '/history', '/export', '/requests', "/requests/{$a->id}", '?show=low', '?show=expiring', '?show=expired', '?show=unused', '?q=zz&place=' . $main->id, '/history?kind=issue&department=' . $dept->id . '&from=' . today()->toDateString()];
    $keep = ['/create', "/{$paper->id}/edit", '/give', '/move', '/import', '/import/empty-file', '/deliveries', '/deliveries/new', "/deliveries/{$d->id}", "/deliveries/{$d2->id}", '/counts', "/counts/{$c->id}", "/counts/{$c2->id}", "/counts/{$c2->id}/sheet", '/requests/new'];
    $try = function ($who, array $pages, bool $open) use ($http, $S) { $w = []; foreach ($pages as $g) { [$st, $h] = $http($who, 'GET', $S . $g); if (($st === 200) !== $open || ($open && preg_match('/Undefined|Whoops|ErrorException/', $h))) { $w[] = "$g $st"; } } return implode(', ', $w); };
    check('all ' . count(array_merge($look, $keep)) . ' pages open for the store keeper', !($w = $try($keeper, array_merge($look, $keep), true)), $w);
    check('and for a Super Admin', !($w = $try($boss, array_merge($look, $keep), true)), $w);
    check('a viewer looks and changes nothing', !($w = $try($viewer, $look, true) . $try($viewer, $keep, false)), $w);
    check('a teacher only asks', !($w = $try($teacher, ['/requests', '/requests/new', "/requests/{$a->id}"], true) . $try($teacher, ['', '/history', '/export', '/give', '/deliveries', '/counts', '/import'], false)), $w);
    check('others see nothing', !($w = $try($nobody, array_merge($look, $keep), false)), $w);
    $w = []; foreach ([$teacher, $viewer, $keeper, $head, $boss] as $who) { foreach (['/admin/equipment', '/admin/equipment/guide'] as $g) { [$st, $h] = $http($who, 'GET', $g); if ($st !== 200 || preg_match('/Undefined|ErrorException/', $h)) { $w[] = "$g $st"; } } }
    check('the start page and the guide open for each of them', !$w, implode(',', $w));
    [, $h] = $http($teacher, 'GET', '/admin/equipment/guide');
    check('the teacher\'s guide has only what they may do', str_contains($h, 'id="supply-ask"') && !str_contains($h, 'id="supply-give"') && !str_contains($h, 'id="find"'));
    $w = []; foreach (PropertyGuide::topics() as $k => $t) { if (str_starts_with($k, 'suppl')) { [$st] = $http($boss, 'GET', parse_url(route($t['to']), PHP_URL_PATH)); if ($st !== 200 || count($t['steps']) < 2) { $w[] = $k; } } }
    check('every guide leads to a page that opens', !$w, implode(',', $w));
    foreach (['' => 'supplies', '/create' => 'supply-add', '/give' => 'supply-give', '/deliveries/new' => 'supply-receive', '/move' => 'supply-move', '/counts' => 'supply-count', '/history' => 'supply-history', '/import' => 'supply-import', '/requests/new' => 'supply-ask'] as $g => $k) {
        if (!str_contains($http($keeper, 'GET', $S . $g)[1], 'data-eq-help="' . $k . '"')) { check("the guide box is on $g", false); }
    }
    foreach (['inventory/item-list', 'inventory/item-stock', 'inventory/item-issue', 'inventory/item-store', 'report/inventory'] as $o) { [$st, , , $to] = $http($boss, 'GET', "/admin/$o"); if ($st !== 302 || !str_contains($to, '/admin/equipment/')) { check("the old page $o leads to the new one", false, "$st $to"); } }
    check('nothing here wrote in the accounts', JournalEntry::count() === $journals);
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
    foreach ($made as $f) { @unlink($f); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
