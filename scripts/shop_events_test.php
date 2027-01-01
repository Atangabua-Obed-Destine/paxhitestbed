<?php
/**
 * Items given out to sell at a ceremony: the sheet, what comes back, what is
 * owed, paying in parts, missing money, mistakes undone, the stock, the
 * accounts left alone until the till is received, and who may do what.
 * Rolled back.
 *
 *   php scripts/shop_events_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{ChartOfAccount, Income, JournalEntry, JournalEntryLine, PaymentAccount, StudentEnroll};
use App\Models\Equipment\{Desk, Item, Loan, Place};
use App\Models\Shop\{Event, Giveback, Sale, SaleLine, Setting, Sheet, SheetBack, Till};
use App\Models\Supply\{Movement, Supply};
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Activity\StaffActivity;
use App\Services\Equipment\{DeskRefusal, LoanDesk};
use App\Services\Shop\{EventSales, Shop};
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
    $people = User::where('status', '1')->where('id', '<>', $boss->id)->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->orderBy('id')->limit(6)->get();
    [$keeper, $manager, $cashier, $manager2, $nobody, $staff] = $people;
    foreach ($people as $p) { $p->syncRoles([]); $p->syncPermissions([]); }
    $keeper->givePermissionTo('shop-sell'); $manager->givePermissionTo('shop-manage', 'shop-sell'); $manager2->givePermissionTo('shop-manage'); $cashier->givePermissionTo('shop-cash');
    $shop = app(Shop::class); $ev = app(EventSales::class);
    Auth::guard('web')->login($keeper);
    $room = Place::create(['name' => 'ZZ Shop', 'kind' => 'store', 'status' => true]);
    $id = fn () => (string) Str::uuid();
    $mary = StudentEnroll::where('status', 1)->latest('id')->first()->student;
    $left = fn (Supply $s) => (float) $s->stocks()->where('place_id', $room->id)->sum('quantity');
    $incomes = Income::count(); $journals = JournalEntry::count();

    $shirt = $shop->saveProduct(null, 'ZZ Shirt', true, [['size' => 'M', 'price' => '5000', 'quantity' => '40']], null, $room->id, $manager)->sizes()->first();
    $mag = $shop->saveProduct(null, 'ZZ Magazine', true, [['size' => '', 'price' => '1000', 'quantity' => '30']], null, $room->id, $manager)->sizes()->first();
    $base = ['event_name' => 'ZZ Graduation', 'event_on' => today()->toDateString(), 'place_id' => $room->id, 'holder_type' => 'student', 'holder_id' => $mary->id, 'due_on' => today()->addDay()->toDateString()];
    $rows = fn ($a, $b) => [['item' => $shirt->id, 'quantity' => $a], ['item' => $mag->id, 'quantity' => $b]];
    $fresh = fn (Sheet $s) => Sheet::with('lines')->find($s->id);

    echo "Giving out\n";
    $once = $id();
    $a = $ev->handOut($keeper, $base + ['rows' => $rows('30', '20'), 'total' => '170000', 'once' => $once]);
    check('30 shirts and 20 magazines: 170,000 to account for', $a->owed === 170000.0 && $a->state === Sheet::OUT);
    check('they left the stock', $left($shirt) === 10.0 && $left($mag) === 10.0);
    check('the button pressed twice makes one sheet', $ev->handOut($keeper, $base + ['rows' => $rows('30', '20'), 'total' => '170000', 'once' => $once])->id === $a->id && $left($shirt) === 10.0);
    check('nothing is written in the accounts', Income::count() === $incomes && JournalEntry::count() === $journals);
    check('it is not a sale', !Sale::where('buyer_id', $mary->id)->where('created_at', '>=', now()->subMinute())->exists());
    check('more than there is: refused', refused(fn () => $ev->handOut($keeper, $base + ['rows' => $rows('11', ''), 'total' => '55000']), 'only 10'));
    check('a refused sheet leaves nothing behind', Sheet::where('event_id', $a->event_id)->count() === 1);
    check('an old price: refused', refused(fn () => $ev->handOut($keeper, $base + ['rows' => $rows('1', ''), 'total' => '4000']), 'price'));
    check('no item: refused', refused(fn () => $ev->handOut($keeper, $base + ['rows' => $rows('', '0'), 'total' => '0']), 'at least one'));
    check('half a shirt: refused', refused(fn () => $ev->handOut($keeper, $base + ['rows' => $rows('1.5', ''), 'total' => '7500']), 'whole'));
    check('nobody chosen: refused', refused(fn () => $ev->handOut($keeper, ['holder_type' => '', 'holder_id' => null] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'who takes'));
    check('an outsider without a phone: refused', refused(fn () => $ev->handOut($keeper, ['holder_type' => 'other', 'holder_name' => 'Aunt Zee'] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'phone'));
    check('a day already past: refused', refused(fn () => $ev->handOut($keeper, ['due_on' => today()->subDay()->toDateString()] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'between'));
    check('a day that does not exist: refused', refused(fn () => $ev->handOut($keeper, ['due_on' => '2027-02-31'] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'Write the day'));
    check('no event name: refused', refused(fn () => $ev->handOut($keeper, ['event_name' => ' '] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'event'));
    check('nobody gives items to themselves', refused(fn () => $ev->handOut($keeper, ['holder_type' => 'staff', 'holder_id' => $keeper->id] + $base + ['rows' => $rows('1', ''), 'total' => '5000']), 'yourself'));
    $zee = $ev->handOut($keeper, ['holder_type' => 'other', 'holder_id' => null, 'holder_name' => 'Aunt Zee', 'holder_phone' => '677 00 00 00', 'event_name' => null, 'event_id' => $a->event_id] + $base + ['rows' => $rows('2', ''), 'total' => '10000']);
    check('an outsider with a phone, same event', $zee->event_id === $a->event_id && $zee->holder() === 'Aunt Zee' && Event::where('name', 'ZZ Graduation')->count() === 1);

    echo "Counting back\n";
    $L = $fresh($a)->lines->keyBy('supply_item_id'); $ls = $L[$shirt->id]->id; $lm = $L[$mag->id]->id;
    check('more than they took: refused', refused(fn () => $ev->countBack($keeper, $a, [$ls => ['back' => '31']], false, null), 'Only 30'));
    check('nothing written and not finished: refused', refused(fn () => $ev->countBack($keeper, $a, [], false, null), 'Write what came back'));
    check('a word for a number: refused', refused(fn () => $ev->countBack($keeper, $a, [$ls => ['back' => '-2']], false, null), 'whole numbers'));
    check('a seller cannot accept damaged items', refused(fn () => $ev->countBack($keeper, $a, [$ls => ['damaged' => '1']], false, 'torn'), 'manages the shop'));
    $o2 = $id();
    $a = $ev->countBack($keeper, $a, [$ls => ['back' => '8'], $lm => ['back' => '5']], true, null, $o2);
    check('8 shirts and 5 magazines came back: 22 and 15 sold, 125,000 owed', $a->owed === 125000.0 && $a->state === Sheet::OWES && $fresh($a)->lines->map->rest()->all() === [22, 15]);
    check('what came back is in the stock again', $left($shirt) === 16.0 && $left($mag) === 15.0);
    check('saved twice: refused', refused(fn () => $ev->countBack($keeper, $a, [$ls => ['back' => '1']], false, null, $o2), 'already saved'));
    check('still nothing in the accounts', Income::count() === $incomes && JournalEntry::count() === $journals);

    echo "The money\n";
    check('no till open: refused', refused(fn () => $shop->payForSheet($keeper, $a, ['amount' => '1000', 'method' => 1]), 'Open your till'));
    $till = $shop->open($keeper, $room->id, '0');
    check('more than is owed: refused', refused(fn () => $shop->payForSheet($keeper, $a, ['amount' => '125001', 'method' => 1]), '125,000'));
    check('no amount: refused', refused(fn () => $shop->payForSheet($keeper, $a, ['amount' => '', 'method' => 1]), 'how much'));
    check('mobile money without its number: refused', refused(fn () => $shop->payForSheet($keeper, $a, ['amount' => '1000', 'method' => 7]), ''));
    $o3 = $id();
    $r1 = $shop->payForSheet($keeper, $a, ['amount' => '100 000', 'method' => 1, 'once' => $o3]);
    $r1b = $shop->payForSheet($keeper, $a, ['amount' => '100000', 'method' => 1, 'once' => $o3]);
    $a = $fresh($a);
    check('100,000 handed in, 25,000 stays under her name', $r1->id === $r1b->id && $a->owed === 25000.0 && $a->state === Sheet::OWES && $a->paid() === 100000.0);
    check('it is an ordinary receipt of the till', str_starts_with($r1->number, 'SH-') && $till->fresh()->taken(1) === 100000.0);
    check('paid-for items cannot also come back', refused(fn () => $ev->countBack($keeper, $a, [$ls => ['back' => '6']], false, null), 'already handed in'));
    $a = $ev->countBack($keeper, $a, [$ls => ['back' => '1']], false, null);
    check('a shirt found later brings it down to 20,000', $a->owed === 20000.0 && $left($shirt) === 17.0);
    check('two damaged without a reason: refused', refused(fn () => $ev->countBack($manager, $a, [$lm => ['damaged' => '1', 'free' => '1']], false, ''), 'Say why'));
    $a = $ev->countBack($manager, $a, [$lm => ['damaged' => '1', 'free' => '1']], false, 'rain; one for the guest');
    check('the manager accepts them: 18,000, and the stock stays', $a->owed === 18000.0 && $left($mag) === 15.0);
    $b = SheetBack::where('sheet_id', $a->id)->where('damaged', 1)->first();
    $a = $ev->undoBack($manager, $b);
    check('undone: 20,000 again', $a->owed === 20000.0 && $fresh($a)->lines->firstWhere('id', $lm)->rest() === 15);
    check('undone twice: refused', refused(fn () => $ev->undoBack($manager, $b), 'already undone'));
    $b = SheetBack::where('sheet_id', $a->id)->where('back', 1)->first();
    $a = $ev->undoBack($manager, $b);
    check('undoing a good one takes it out of the stock', $a->owed === 25000.0 && $left($shirt) === 16.0);

    echo "Missing money\n";
    check('a seller cannot cancel it', refused(fn () => $ev->waive($keeper, $a, 'stolen at the gate'), 'did not give out'));
    check('a reason is needed', refused(fn () => $ev->waive($manager, $a, 'x'), 'Say why'));
    check('a sheet not counted cannot be cancelled', refused(fn () => $ev->waive($manager, $zee, 'never mind it'), 'Count'));
    $a = $ev->waive($manager, $a, 'stolen at the gate');
    check('cancelled by the manager: finished', $a->state === Sheet::DONE && $a->owed === 0.0 && $a->waived === 25000.0);
    check('nothing more can be paid', refused(fn () => $shop->payForSheet($keeper, $a, ['amount' => '1', 'method' => 1]), 'Nothing is left'));
    $a = $ev->unwaive($manager, $a);
    check('asked for again', $a->state === Sheet::OWES && $a->owed === 25000.0);
    $own = $ev->handOut($manager2, $base + ['rows' => $rows('1', ''), 'total' => '5000']); $own = $ev->countBack($manager2, $own, [], true, null);
    check('who gave the items out cannot cancel their money', refused(fn () => $ev->waive($manager2, $own, 'let it go please'), 'did not give out'));
    $mine = $ev->handOut($keeper, ['holder_type' => 'staff', 'holder_id' => $manager->id] + $base + ['rows' => $rows('1', ''), 'total' => '5000']);
    $shop->open($manager, $room->id, '0');
    check('a holder cannot count, pay or cancel their own sheet', refused(fn () => $ev->countBack($manager, $mine, [], true, null), 'yourself') && refused(fn () => $shop->payForSheet($manager, $mine, ['amount' => '100', 'method' => 1]), 'yourself') && refused(fn () => $ev->waive($manager, $mine, 'for me please'), 'did not give out'));

    echo "Other endings\n";
    $x = $ev->handOut($keeper, $base + ['rows' => $rows('2', ''), 'total' => '10000']);
    $was = $left($shirt); $x = $ev->countBack($keeper, $x, [$fresh($x)->lines[0]->id => ['back' => '2']], false, null);
    check('everything came back: finished by itself', $x->state === Sheet::DONE && $left($shirt) === $was + 2);
    $shop->payForSheet($keeper, $zee, ['amount' => '10000', 'method' => 1]); $zee = $fresh($zee);
    check('everything paid before counting: finished, all sold', $zee->state === Sheet::DONE && $zee->counted_at !== null);
    $line = SaleLine::where('sheet_id', $zee->id)->first();
    check('a seller cannot pay event money back', refused(fn () => $shop->takeBack($keeper, $line, 1, null, true, 'wrong person'), 'manages the shop'));
    $keeper->givePermissionTo('shop-manage'); $keeper = User::find($keeper->id);
    $stock = $left($shirt); $shop->takeBack($keeper, $line, 1, null, true, 'wrong person'); $zee = $fresh($zee);
    check('paid back by a manager: owed again, no stock touched', $zee->owed === 10000.0 && $zee->state === Sheet::OWES && $left($shirt) === $stock);
    $keeper->revokePermissionTo('shop-manage'); $keeper = User::find($keeper->id);
    // Two expiry dates: the one that expires last comes back.
    $drink = $shop->saveProduct(null, 'ZZ Drink', true, [['size' => '', 'price' => '500']], null, $room->id, $manager)->sizes()->first();
    $store = app(App\Services\Supply\SupplyStore::class); $store->opening($drink, $room, 3, '2028-01-01'); $store->opening($drink, $room, 3, '2029-01-01');
    $d = $ev->handOut($keeper, $base + ['rows' => [['item' => $drink->id, 'quantity' => 5]], 'total' => '2500']);
    $ev->countBack($keeper, $d, [$fresh($d)->lines[0]->id => ['back' => '3']], true, null);
    check('unsold food goes back with its own expiry dates', $drink->stocks()->orderBy('lot')->pluck('quantity')->map(fn ($q) => (float) $q)->all() === [1.0, 3.0]);

    echo "Into the accounts\n";
    $mapped = (new BudgetLineChoices())->categories(BudgetLineChoices::INCOME)->first(fn ($c) => Shop::notReady((int) $c['id']) === null)['id'];
    Setting::current()->update(['income_category_id' => $mapped]);
    $paid = $till->fresh()->taken(1); $till = $shop->close($keeper, [], (string) (int) $paid, null);
    check('closed, and still not in the accounts', Income::count() === $incomes && JournalEntry::count() === $journals);
    $shop->receive($till, $cashier, [1 => (string) (int) $paid], [], null);
    check('received: one income, of what was handed in', Income::count() === $incomes + 1 && (float) Income::latest('id')->value('amount') === 100000.0 && JournalEntry::count() === $journals + 1);

    echo "Pages\n";
    foreach (['given' => 200, 'given/new' => 200, "given/$a->id" => 200, "given/$a->id/sheet" => 200, "events/$a->event_id" => 200, "events/$a->event_id/export" => 200] as $p => $code) {
        [$c, $body] = $http($keeper, 'GET', "$S/$p"); check("seller: $p", $c === $code, $c . substr(strip_tags($body), 0, 200));
    }
    [$c, $body] = $http($manager, 'GET', "$S/given/$a->id"); check('the manager sees damaged, free and cancel', $c === 200 && str_contains($body, '[damaged]') && str_contains($body, 'cancel-missing'));
    [$c, $body] = $http($keeper, 'GET', "$S/given/$a->id"); check('the seller does not', !str_contains($body, '[damaged]') && !str_contains($body, 'cancel-missing'));
    [$c, $body] = $http($cashier, 'GET', "$S/events/$a->event_id"); check('the accountant sees the result: 100,000 in the accounts', $c === 200 && preg_match('/100,000<\/b>FCFA already/', $body));
    [$c] = $http($cashier, 'GET', "$S/given/new"); check('the accountant does not give out', $c === 403);
    [$c] = $http($cashier, 'POST', "$S/given/$a->id/pay", ['amount' => 1, 'method' => 1]); check('nor take the money', $c === 403);
    [$c] = $http($keeper, 'POST', "$S/given/$a->id/cancel-missing", ['reason' => 'please']); check('a seller cannot cancel by address', $c === 403);
    foreach (['given', 'given/new', "given/$a->id", "events/$a->event_id"] as $p) { [$c] = $http($nobody, 'GET', "$S/$p"); check("no right: $p is closed", $c === 403, $c); }
    [$c, , , $to] = $http($keeper, 'POST', "$S/given", $base + ['rows' => $rows('1', '1'), 'total' => '6000', 'once' => $id()]); check('given out on the page, to the printed sheet', $c === 302 && str_contains($to, '/sheet?new=1'), $to);
    [$c, , $e] = $http($keeper, 'POST', "$S/given", $base + ['rows' => $rows('900', ''), 'total' => '1']); check('a refusal is said on the page', str_contains($e, 'at most'), $e);
    [$c, $body] = $http($keeper, 'GET', "$S/who?type=student&id=$mary->id"); check('the selling screen knows she has items', $c === 200 && (json_decode($body)->person->owes ?? 0) > 0 && count(json_decode($body)->person->sheets) > 0);
    [$c, $body] = $http($manager, 'GET', "$S/report"); check('the shop report counts event sales', $c === 200 && str_contains($body, 'at events') && str_contains($body, 'still have to bring'));
    [$c, $body] = $http($keeper, 'GET', "$S/sales/$r1->id/receipt?new=1"); check('the receipt leads back to the sheet', $c === 200 && str_contains($body, "given/$a->id") && str_contains($body, 'Received by'));
    [$c, $body] = $http($manager, 'GET', '/admin/equipment'); check('the start page', $c === 200 && str_contains($body, 'from an event'));
    [$c, $body] = $http($manager, 'GET', '/admin/equipment/guide'); check('the guide explains it', $c === 200 && str_contains($body, 'shop-events-back'));
    Sheet::whereKey($a->id)->update(['due_on' => today()->subDay()]);
    check('late people are in the activity bubble', collect((new StaffActivity())->items($keeper->fresh()))->contains('key', 'shop_events'));
    check('a student with a sheet cannot be deleted', str_contains(json_encode(app(App\Services\DeleteGuard::class)->holds($mary)), 'taken to sell'));
    check('every page has its guide', !array_diff(['shop-events', 'shop-events-back', 'shop-events-result'], array_keys(PropertyGuide::topics())));
} catch (Throwable $e) {
    $fail++; echo '  CRASH ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . substr($e->getTraceAsString(), 0, 900) . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
