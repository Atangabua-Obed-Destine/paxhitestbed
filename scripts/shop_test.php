<?php
/**
 * The school shop: items with sizes, tills, selling, double presses, prices
 * that change, mobile money numbers, returns and exchanges, lost items paid
 * for, the count of the drawer, receiving the money into the accounts once,
 * cancelling it, and who may open what. Rolled back.
 *
 *   php scripts/shop_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{ChartOfAccount, Income, JournalEntry, JournalEntryLine, PaymentAccount, StudentEnroll};
use App\Models\Equipment\{Desk, Item, Loan, Place};
use App\Models\Shop\{Giveback, Product, Sale, Setting, Till};
use App\Models\Supply\{Movement, Supply};
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Activity\StaffActivity;
use App\Services\Equipment\{DeskRefusal, LoanDesk};
use App\Services\Shop\Shop;
use App\Support\PropertyGuide;
use App\User;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;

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
$http = function ($who, string $method, string $uri, array $data = []) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout();
    app('session.store')->flush(); app('session.store')->start();
    if ($who) { Auth::guard('web')->login($who); }
    $r = Illuminate\Http\Request::create($uri, $method, $data);
    $r->headers->set('Accept', 'text/html');
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    ob_start(); $res instanceof Symfony\Component\HttpFoundation\StreamedResponse ? $res->sendContent() : print $res->getContent();
    $body = ob_get_clean();
    $errors = app('session.store')->get('errors');
    return [$res->getStatusCode(), $body, $errors ? implode(' | ', collect($errors->getBags())->flatMap(fn ($b) => $b->all())->all()) : '', (string) $res->headers->get('Location')];
};
$S = '/admin/equipment/shop';

DB::beginTransaction();
try {
    $boss = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    $people = User::where('status', '1')->where('id', '<>', $boss->id)->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->orderBy('id')->limit(5)->get();
    [$seller, $manager, $cashier, $seller2, $nobody] = $people;
    foreach ($people as $p) { $p->syncRoles([]); $p->syncPermissions([]); }
    $seller->givePermissionTo('shop-sell'); $seller2->givePermissionTo('shop-sell'); $manager->givePermissionTo('shop-manage', 'shop-sell'); $cashier->givePermissionTo('shop-cash');
    $shop = app(Shop::class);
    Auth::guard('web')->login($seller);
    Setting::current()->update(['income_category_id' => null, 'return_days' => 14]);
    $room = Place::create(['name' => 'ZZ Shop', 'kind' => 'store', 'status' => true]);
    $other = Place::create(['name' => 'ZZ Back store', 'kind' => 'store', 'status' => true]);
    $left = fn (Supply $s, ?Place $p = null) => (float) $s->stocks()->when($p, fn ($q) => $q->where('place_id', $p->id))->sum('quantity');
    $id = fn () => (string) Str::uuid();
    $incomes = Income::count(); $journals = JournalEntry::count();

    echo "\n=== items and prices ===\n";
    [$st, , $err] = $http($manager, 'POST', "$S/items", ['name' => ' ZZ  T-shirt', 'place_id' => $room->id, 'least' => 2, 'rows' => [['size' => 'm', 'price' => '5 000', 'quantity' => 10], ['size' => 'L', 'price' => '5,000', 'quantity' => 3], ['size' => 'XXL', 'price' => 6000, 'quantity' => 4], ['size' => '', 'price' => '', 'quantity' => '']]]);
    $shirt = Product::where('name', 'ZZ T-shirt')->first();
    check('an item with sizes, each with its price and stock', $st === 302 && $shirt && $shirt->sizes->pluck('size')->all() === ['M', 'L', 'XXL'] && $shirt->sizes->pluck('sale_price')->all() === [5000.0, 5000.0, 6000.0] && $left($shirt->sizes[0], $room) === 10.0, $err);
    [$M, $L, $X] = $shirt->sizes->all();
    check('each size is in the store book', $M->name === 'ZZ T-shirt, M' && $M->movements()->value('kind') === 'opening');
    [, , $err] = $http($manager, 'POST', "$S/items", ['name' => 'zz t-shirt', 'rows' => [['price' => 100]]]);
    check('not twice under one name', str_contains($err, 'already'), $err);
    [, , $err] = $http($manager, 'POST', "$S/items", ['name' => 'ZZ Cap', 'rows' => [['size' => 'S', 'price' => 100], ['size' => 's ', 'price' => 200]]]);
    check('not the same size twice, and nothing half saved', str_contains($err, 'twice') && Product::where('name', 'ZZ Cap')->doesntExist(), $err);
    foreach (['', '0', '-5', '12.5', 'abc'] as $bad) { [, , $err] = $http($manager, 'POST', "$S/items", ['name' => 'ZZ Cap', 'rows' => [['size' => 'S', 'price' => $bad]]]); if ($err === '') break; }
    check('a price is a whole amount above zero', $err !== '' && Product::where('name', 'ZZ Cap')->doesntExist());
    $mag = Supply::create(['name' => 'ZZ Magazine', 'unit' => 'copy', 'status' => true, 'last_cost' => 600]);
    app(App\Services\Supply\SupplyStore::class)->opening($mag, $room, 50, 'none');
    $http($manager, 'POST', "$S/items", ['name' => 'ZZ Magazine', 'rows' => [['price' => 1000]]]);
    $mag->refresh();
    check('something the store already keeps is sold from the same stock', $mag->for_sale && $mag->sale_price === 1000.0 && Supply::where('name', 'ZZ Magazine')->count() === 1 && $left($mag) === 50.0);

    echo "\n=== who may open what ===\n";
    $pages = ['sell', 'sales', 'tills', 'tills/open', 'items', 'report', 'settings', 'export'];
    $codes = fn ($u) => array_map(fn ($p) => $http($u, 'GET', "$S/$p")[0], $pages);
    check('a seller sells, and sees neither prices nor reports', $codes($seller) === [302, 200, 200, 200, 403, 403, 403, 403], implode(',', $codes($seller)));
    check('who receives money does not sell or set prices', $codes($cashier) === [403, 200, 200, 403, 403, 200, 200, 200], implode(',', $codes($cashier)));
    check('others see nothing', count(array_unique($codes($nobody))) === 1 && $codes($nobody)[0] === 403);
    check('the shop opens no school fees', !$seller->canAny(['fees-student-due', 'fees-student-report', 'income-view', 'student-view']));
    check('the start page and the guide open for a seller', $http($seller, 'GET', '/admin/equipment')[0] === 200 && str_contains($http($seller, 'GET', '/admin/equipment/guide')[1], 'id="shop-sell"') && !str_contains($http($seller, 'GET', '/admin/equipment/guide')[1], 'id="shop-money"'));

    echo "\n=== the till ===\n";
    $sale = fn (array $d = []) => $d + ['once' => $id(), 'rows' => [['item' => $M->id, 'quantity' => 1]], 'buyer_type' => 'other', 'method' => 1, 'total' => 5000];
    check('nothing is sold before it is open', refused(fn () => $shop->sell($seller, $sale()), 'Open your till'));
    [, , $err] = $http($seller, 'POST', "$S/tills/open", ['opening_change' => '2000']);
    check('the room has to be chosen', $err !== '' && !Till::openOf($seller->id));
    [$st, , $err, $to] = $http($seller, 'POST', "$S/tills/open", ['place_id' => $room->id, 'opening_change' => '2 000']);
    $till = Till::openOf($seller->id);
    check('opened, with the change it starts with', $till && $till->opening_change === 2000.0 && str_ends_with($to, '/sell'), $err);
    check('one open till each', refused(fn () => $shop->open($seller, $room->id, 0), 'already open'));
    check('the selling page opens', $http($seller, 'GET', "$S/sell")[0] === 200);

    echo "\n=== selling ===\n";
    $enrol = StudentEnroll::whereNotNull('matricule')->where('matricule', '<>', '')->whereNotNull('student_id')->whereHas('student', fn ($q) => $q->where('status', 1))->first();
    [$st, $body] = $http($seller, 'GET', "$S/who?code=" . urlencode($enrol->matricule));
    $j = json_decode($body, true);
    check('a card or matricule finds the student', $st === 200 && $j['person']['type'] === 'student' && (int) $j['person']['id'] === (int) $enrol->student_id);
    check('and tells nothing about fees or marks', array_keys($j['person']) === ['type', 'id', 'name', 'detail', 'charges', 'owes', 'sheets', 'before']);
    [$st, $body] = $http($seller, 'GET', "$S/who?code=" . urlencode($enrol->student->first_name));
    check('a name finds people', $st === 200 && (isset(json_decode($body, true)['people']) || isset(json_decode($body, true)['person'])));
    check('"%" is not everybody', $http($seller, 'GET', "$S/who?code=" . urlencode('%%%'))[0] === 404);
    $d = $sale(['rows' => [['item' => $M->id, 'quantity' => 2], ['item' => $mag->id, 'quantity' => 1]], 'buyer_type' => 'student', 'buyer_id' => $enrol->student_id, 'given' => '15 000', 'total' => '11,000']);
    [$st, , $err, $to] = $http($seller, 'POST', "$S/sell", $d);
    $a = Sale::latest('id')->first();
    check('sold: receipt, stock, change', $st === 302 && $a && $a->total === 11000.0 && $a->change() === 4000.0 && $left($M) === 8.0 && $left($mag) === 49.0 && str_contains($to, "/sales/{$a->id}/receipt"), $err);
    check('the buyer is on the receipt and in the store book', $a->buyer_name !== null && Movement::where('kind', 'sale')->where('source_id', $a->id)->where('to_type', 'student')->where('to_id', $enrol->student_id)->count() === 2);
    [$st, $html] = $http($seller, 'GET', "$S/sales/{$a->id}/receipt?new=1");
    check('the receipt prints', $st === 200 && str_contains($html, $a->number) && str_contains($html, '11,000') && str_contains($html, '4,000'));
    [, , , $to] = $http($seller, 'POST', "$S/sell", $d);
    check('pressed twice, sold once, and the same receipt opens', Sale::where('once', $d['once'])->count() === 1 && $left($M) === 8.0 && str_contains($to, "/sales/{$a->id}/receipt"));
    check('nobody chosen, nothing sold', refused(fn () => $shop->sell($seller, $sale(['buyer_type' => null])), 'who is buying'));
    check('more than there is', refused(fn () => $shop->sell($seller, $sale(['rows' => [['item' => $L->id, 'quantity' => 4]], 'total' => 20000])), 'only 3'));
    check('never half a T-shirt, or a negative one', refused(fn () => $shop->sell($seller, $sale(['rows' => [['item' => $M->id, 'quantity' => '0.5']], 'total' => 2500])), 'whole') && refused(fn () => $shop->sell($seller, $sale(['rows' => [['item' => $M->id, 'quantity' => '-1']]])), 'above zero'));
    check('the price comes from the shop, not from the page', refused(fn () => $shop->sell($seller, $sale(['total' => 1])), 'now 5,000'));
    check('less money than the total', refused(fn () => $shop->sell($seller, $sale(['given' => 4000])), 'less than'));
    check('something the shop does not sell', refused(fn () => $shop->sell($seller, $sale(['rows' => [['item' => Supply::create(['name' => 'ZZ Chalk', 'unit' => 'box', 'status' => true])->id, 'quantity' => 1]], 'total' => 0])), 'does not sell'));
    check('on credit is not possible', refused(fn () => $shop->sell($seller, $sale(['method' => 9])), 'how it is paid') && refused(fn () => $shop->sell($seller, $sale(['method' => 3])), 'transaction number'));
    $b = $shop->sell($seller, $sale(['method' => 3, 'reference' => ' mp 2701.99 ', 'buyer_name' => 'ZZ Visitor']));
    check('mobile money, with its number', $b->reference === 'MP2701.99' && $b->buyer_name === 'ZZ Visitor');
    check('one mobile payment cannot pay two sales', refused(fn () => $shop->sell($seller, $sale(['method' => 3, 'reference' => 'MP2701.99'])), $b->number));
    check('numbers follow each other', (int) substr($b->number, -5) === (int) substr($a->number, -5) + 1);
    check('a refused sale leaves no trace', Sale::where('till_id', $till->id)->count() === 2 && $left($M) === 7.0 && $left($L) === 3.0);
    $M->update(['sale_price' => 5500]);
    check('a price changed while selling is said', refused(fn () => $shop->sell($seller, $sale()), 'now 5,500'));
    $M->update(['sale_price' => 5000]);
    check('the old receipt keeps its price', $a->lines()->first()->price === 5000.0);

    echo "\n=== brought back ===\n";
    $line = $a->lines()->where('supply_item_id', $M->id)->first(); $mline = $a->lines()->where('supply_item_id', $mag->id)->first();
    [$st, , $err] = $http($seller, 'POST', "$S/sales/line/{$line->id}/back", ['once' => $id(), 'what' => 'size', 'quantity' => 1, 'new_id' => $L->id, 'state' => 'good', 'reason' => 'ZZ small']);
    check('another size: one in, one out, no money', $st === 302 && $left($M) === 8.0 && $left($L) === 2.0 && Giveback::where('sale_id', $a->id)->sum('amount') == 0 && $line->fresh()->kept() === 1, $err);
    check('not for a size with another price', refused(fn () => $shop->takeBack($seller, $line, 1, $X->id, true, 'x'), 'another price'));
    check('not for another item', refused(fn () => $shop->takeBack($seller, $line, 1, $mag->id, true, 'x'), 'another size'));
    $once = $id();
    $shop->takeBack($seller, $mline, 1, null, false, 'ZZ torn', $once);
    check('money back; a damaged one does not return to the shelf', $left($mag) === 49.0 && Giveback::latest('id')->first()->amount === 1000.0 && $till->taken(1) === 10000.0);
    check('pressed twice, paid back once', refused(fn () => $shop->takeBack($seller, $line, 1, null, true, 'x', $once), 'already saved'));
    check('not more than was bought', refused(fn () => $shop->takeBack($seller, $line, 2, null, true, 'x'), 'At most 1') && refused(fn () => $shop->takeBack($seller, $mline, 1, null, true, 'x'), 'already came back'));
    check('a seller without a till cannot', refused(fn () => $shop->takeBack($seller2, $line, 1, null, true, 'x'), 'Open your till'));
    DB::table('shop_sales')->where('id', $a->id)->update(['created_at' => now()->subDays(15)]);
    check('too late for the seller', refused(fn () => $shop->takeBack($seller, $line, 1, null, true, 'x'), 'more than 14 days'));
    $mt = $shop->open($manager, $room->id, 0);
    check('a till never pays back more than it took', refused(fn () => $shop->takeBack($manager, $line, 1, null, true, 'x'), 'only taken 0'));
    DB::table('shop_sales')->where('id', $a->id)->update(['created_at' => now()]);
    check('the sale page opens', $http($seller, 'GET', "$S/sales/{$a->id}")[0] === 200);

    echo "\n=== lost items are paid for ===\n";
    $desk = Desk::first() ?? Desk::create(['name' => 'ZZ Desk']);
    $item = Item::create(['code' => 'ZZCALC', 'name' => 'ZZ Calculator', 'state' => 'active', 'lendable' => true, 'desk_id' => $desk->id]);
    $loan = Loan::create(['equipment_item_id' => $item->id, 'borrower_type' => 'student', 'borrower_id' => $enrol->student_id, 'purpose' => 'self', 'desk_id' => $desk->id, 'lent_at' => now()->subDays(3), 'due_at' => now()->subDay(), 'lent_by' => $boss->id, 'status' => 'out']);
    $ld = app(LoanDesk::class);
    check('only what is lost or damaged', refused(fn () => $ld->charge($loan, 9000, $boss->id), 'lost or damaged'));
    $ld->markLost($loan, 'ZZ lost it', $boss->id);
    check('the page asks what to do', str_contains($http($boss, 'GET', '/admin/equipment/out-now')[1], 'Not decided'));
    $http($boss, 'POST', "/admin/equipment/loans/{$loan->id}/charge", ['amount' => '9 000']);
    check('the amount is asked', $loan->fresh()->charge_amount === 9000.0);
    $j = json_decode($http($seller, 'GET', "$S/who?code=" . urlencode($enrol->matricule))[1], true);
    check('the seller sees it', ($j['person']['charges'][0]['id'] ?? 0) === $loan->id && (float) $j['person']['charges'][0]['amount'] === 9000.0);
    check('nobody else pays it by mistake', refused(fn () => $shop->sell($seller, ['charges' => [$loan->id], 'rows' => []] + $sale(['total' => 9000])), 'somebody else'));
    $c = $shop->sell($seller, ['charges' => [$loan->id], 'rows' => [], 'buyer_type' => 'student', 'buyer_id' => $enrol->student_id] + $sale(['total' => 9000]));
    check('paid, on a receipt', $c->total === 9000.0 && $loan->fresh()->charge_sale_id === $c->id && Loan::unpaid()->whereKey($loan->id)->doesntExist());
    check('only once', refused(fn () => $shop->sell($seller, ['charges' => [$loan->id], 'rows' => [], 'buyer_type' => 'student', 'buyer_id' => $enrol->student_id] + $sale(['total' => 9000])), 'already settled'));
    check('a seller cannot pay it back', refused(fn () => $shop->takeBack($seller, $c->lines()->first(), 1, null, true, 'x'), 'manages the shop'));
    check('a buyer is not erased', collect((new ReflectionMethod(App\Services\DeleteGuard::class, 'studentHolds'))->invoke(app(App\Services\DeleteGuard::class), $enrol->student))->flatten()->contains(fn ($x) => str_contains((string) $x, 'shop receipt')));

    echo "\n=== closing ===\n";
    $html = $http($seller, 'GET', "$S/tills/close")[1];
    check('the seller is not told what to find', !str_contains($html, '19,000') && !str_contains($html, '21,000') && !str_contains($http($seller, 'GET', "$S/tills/{$till->id}")[1], 'To hand over'));
    [, , $err] = $http($seller, 'POST', "$S/tills/close", []);
    check('the drawer has to be counted', $err !== '' && $till->fresh()->state === 'open');
    // Cash: 11,000 + 9,000 - 1,000 = 19,000, with 2,000 to start: 21,000. Counted 20,500.
    [$st, , $err] = $http($seller, 'POST', "$S/tills/close", ['notes' => [10000 => 2, 500 => 1], 'counted_cash' => '999']);
    $till->refresh()->load('money');
    check('closed: the notes are added up, and 500 are short', $till->state === 'closed' && $till->counted_cash === 20500.0 && $till->difference() === -500.0 && $till->money->pluck('expected', 'method')->all() === [1 => 19000.0, 3 => 5000.0], $err);
    check('nothing more is sold on it', refused(fn () => $shop->sell($seller, $sale()), 'Open your till'));
    check('nothing is in the accounts yet', Income::count() === $incomes && JournalEntry::count() === $journals);
    check('the accountant is told, the seller sees their own', collect((new StaffActivity())->items($cashier->fresh()))->contains('key', 'shop_money') && $http($seller, 'GET', "$S/tills/{$till->id}")[0] === 200 && $http($seller2, 'GET', "$S/tills/{$till->id}")[0] === 403);

    echo "\n=== receiving the money ===\n";
    $give = ['received' => [1 => '18 500', 3 => 5000], 'note' => 'ZZ gave too much change'];
    check('not before the accounts know where', str_contains($http($cashier, 'POST', "$S/tills/{$till->id}/receive", $give)[2], 'shop settings') && $till->fresh()->state === 'closed');
    $cat = (new BudgetLineChoices())->categories(BudgetLineChoices::INCOME)->first(fn ($c) => Shop::notReady((int) $c['id']) === null);
    check('there is a usable income category to test with', (bool) $cat);
    $bad = App\Models\IncomeCategory::create(['title' => 'ZZ unlinked', 'slug' => 'zz-unlinked', 'status' => 1]);
    check('a category that goes nowhere is refused', $http($cashier, 'PUT', "$S/settings", ['income_category_id' => $bad->id, 'return_days' => 14])[2] !== '' && !Setting::current()->income_category_id);
    $http($cashier, 'PUT', "$S/settings", ['income_category_id' => $cat['id'], 'return_days' => 14, 'receipt_note' => 'ZZ thanks']);
    check('the category is chosen', (int) Setting::current()->income_category_id === (int) $cat['id']);
    check('the seller cannot receive', $http($seller, 'POST', "$S/tills/{$till->id}/receive", $give)[0] === 403);
    $seller->givePermissionTo('shop-cash');
    check('nor with the right, their own', refused(fn () => $shop->receive($till, $seller->fresh(), $give['received'], [], 'x'), 'Somebody else'));
    $seller->revokePermissionTo('shop-cash');
    check('a difference needs a reason', refused(fn () => $shop->receive($till, $cashier, $give['received'], [], ''), 'not what was sold'));
    check('every way of paying is answered', refused(fn () => $shop->receive($till, $cashier, [1 => 19000], [], 'x'), 'even if it is 0'));
    [$st, $html] = $http($cashier, 'POST', "$S/tills/{$till->id}/check", $give);
    check('the review shows what will be written, and writes nothing', $st === 200 && str_contains($html, '23,500') && str_contains($html, '500 FCFA are missing') && $till->fresh()->state === 'closed' && Income::count() === $incomes);
    $box = PaymentAccount::create(['title' => 'ZZ Box', 'status' => 1, 'opening_balance' => 0, 'current_balance' => 100, 'created_by' => $boss->id] + (($t = DB::table('payment_account_types')->value('id')) ? ['account_type_id' => $t] : []));
    $http($cashier, 'POST', "$S/tills/{$till->id}/receive", $give + ['accounts' => [1 => $box->id]]);
    $till->refresh()->load('money.income');
    $in = Income::where('reference', 'SHOP-' . $till->id)->get();
    check('received: one income for each way of paying, of what really came', $till->state === 'received' && $in->count() === 2 && $in->sum('amount') == 23500 && $till->missing() === -500.0);
    $je = JournalEntry::where('reference_type', 'income')->whereIn('reference_id', $in->pluck('id'))->get();
    $ln = JournalEntryLine::whereIn('journal_entry_id', $je->pluck('id'))->get();
    check('posted to the ledger, balanced', $ln->sum('debit') == 23500 && $ln->sum('credit') == 23500, $ln->sum('debit'));
    check('the cash box is up to date', (float) $box->fresh()->current_balance === 18600.0);
    check('not twice', refused(fn () => $shop->receive($till, $cashier, $give['received'], [], 'x'), 'already received') && Income::where('reference', 'SHOP-' . $till->id)->count() === 2);
    $boss->hasRole('Super Admin') && $http($boss, 'DELETE', "/admin/account/income/{$in[0]->id}");
    check('the income is not erased behind the till', Income::whereKey($in[0]->id)->exists());
    $http($cashier, 'POST', "$S/tills/{$till->id}/undo");
    $net = JournalEntryLine::whereIn('journal_entry_id', JournalEntry::whereIn('reference_type', ['income', 'income_reversal'])->whereIn('reference_id', $in->pluck('id'))->pluck('id'))->selectRaw('account_id, sum(debit) - sum(credit) as n')->groupBy('account_id')->pluck('n');
    check('a mistake is cancelled everywhere', $till->fresh()->state === 'closed' && Income::where('reference', 'SHOP-' . $till->id)->doesntExist() && $net->every(fn ($n) => abs($n) < 0.01) && (float) $box->fresh()->current_balance === 100.0);
    $shop->receive($till, $cashier, [1 => 19000, 3 => 5000], [], null);
    check('and received again, this time all of it', $till->fresh()->load('money')->missing() === 0.0 && Income::where('reference', 'SHOP-' . $till->id)->sum('amount') == 24000);

    echo "\n=== days, closed months, reports ===\n";
    $old = $shop->open($seller, $room->id, 0);
    $shop->sell($seller, $sale());
    DB::table('shop_tills')->where('id', $old->id)->update(['opened_at' => now()->subDay()]);
    check('a till from yesterday must be closed first', refused(fn () => $shop->sell($seller, $sale()), 'still open from') && str_ends_with($http($seller, 'GET', "$S/sell")[3], '/tills/close') && collect((new StaffActivity())->items($seller->fresh()))->contains('key', 'shop_open'));
    $shop->close($seller, [], '5,000', null);
    $old->refresh();
    check('sold yesterday, recorded yesterday', Shop::incomeDate($old) === now()->subDay()->toDateString() || !App\Models\FiscalYear::periodForDate(now()->subDay()));
    if ($p = App\Models\FiscalYear::periodForDate($old->opened_at)) { $was = $p->is_closed; $p->forceFill(['is_closed' => true])->save(); check('unless that month is closed: then today', Shop::incomeDate($old) === today()->toDateString()); $p->forceFill(['is_closed' => $was])->save(); }
    $empty = $shop->close($manager, [], '0', null); $shop->receive($empty, $cashier, [1 => 0], [], null);
    check('an empty till records nothing', $empty->fresh()->state === 'received' && Income::where('reference', 'SHOP-' . $empty->id)->doesntExist());
    [$st, $html] = $http($manager, 'GET', "$S/report");
    check('what was sold, without what came back', $st === 200 && str_contains($html, 'ZZ T-shirt, M') && !str_contains($html, 'ZZ Magazine'));
    $kept = DB::table('shop_sale_lines')->selectRaw('sum((quantity - returned) * price) as n')->whereIn('sale_id', Sale::whereIn('till_id', [$till->id, $old->id])->select('id'))->value('n');
    check('items sold add up to the money of the tills', (float) $kept === 29000.0, $kept);
    check('both Excel files open', str_starts_with($http($cashier, 'GET', "$S/export")[1], 'PK') && str_starts_with($http($cashier, 'GET', "$S/export?what=sales")[1], 'PK'));
    check('a seller sees only their own sales', !str_contains($http($seller2, 'GET', "$S/sales")[1], $a->number) && str_contains($http($seller2, 'GET', "$S/sales?q={$a->number}")[1], $a->number));
    check('an item already sold stays in the list', $http($manager, 'DELETE', "$S/items/{$shirt->id}")[0] === 302 && Product::whereKey($shirt->id)->exists());
    $http($manager, 'PUT', "$S/items/{$shirt->id}", ['name' => 'ZZ T-shirt', 'status' => 1, 'rows' => [['id' => $M->id, 'size' => 'M', 'price' => 5000, 'sell' => 1], ['id' => $L->id, 'size' => 'L', 'price' => 4500], ['id' => $X->id, 'size' => 'XXL', 'price' => 6000, 'sell' => 1]]]);
    check('a size is taken out of the shop and a price changed', !$L->fresh()->for_sale && $L->fresh()->sale_price === 4500.0 && $M->fresh()->for_sale);
    foreach (['tills', "tills/{$till->id}", 'items', "items/{$shirt->id}/edit", 'items/create', 'settings', 'report', 'sales', "sales/{$a->id}"] as $u) { $r = $http($boss, 'GET', "$S/$u"); if ($r[0] !== 200) break; }
    check('every page opens', $r[0] === 200, "$u {$r[0]}");
    check('every guide topic leads somewhere', collect(PropertyGuide::topics())->every(fn ($t) => route($t['to']) && count($t['steps']) >= 3));
} catch (Throwable $e) {
    $fail++; echo "  CRASH {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}\n" . implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 6)) . "\n";
} finally {
    while (DB::transactionLevel() > 0) { DB::rollBack(); }
}
check('nothing is left behind', Product::where('name', 'like', 'ZZ%')->doesntExist() && Income::count() === ($incomes ?? -1));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
