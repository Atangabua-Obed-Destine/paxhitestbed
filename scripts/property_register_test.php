<?php
/**
 * Stores and property: rooms, adding items one by one and by the dozen, codes,
 * moves and their history, repairs, the Excel list (checked first, added once,
 * all or nothing), the asset register link, who may open what, and that every
 * guide leads to a page that opens. Rolled back.
 *
 *   php scripts/property_register_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Equipment\{Item, Loan, Move, Place, Repair};
use App\Models\{ClassRoom, FixedAsset, FixedAssetCategory, JournalEntry};
use App\Services\Equipment\{DeskRefusal, LoanDesk, PropertyImport, PropertyRegister};
use App\Support\PropertyGuide;
use App\User;
use Illuminate\Support\Facades\{Auth, DB, File};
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
$sheet = function (array $rows): string {
    $book = new Spreadsheet();
    $head = array_column(PropertyImport::columns(), 0);
    $book->getActiveSheet()->fromArray($head, null, 'A1');
    foreach ($rows as $n => $row) {
        foreach (array_keys(PropertyImport::columns()) as $c => $key) {
            if (isset($row[$key])) { $book->getActiveSheet()->setCellValueByColumnAndRow($c + 1, $n + 2, $row[$key]); }
        }
    }
    $f = storage_path('app/zz-property-test-' . uniqid() . '.xlsx');
    IOFactory::createWriter($book, 'Xlsx')->save($f);
    return $f;
};
$upload = fn (string $f) => new Illuminate\Http\UploadedFile($f, 'list.xlsx', null, null, true);
$made = [];
$journals = JournalEntry::count();

DB::beginTransaction();
try {
    $admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    $people = User::where('status', '1')->whereNotNull('staff_id')->where('staff_id', '<>', '')->where('id', '<>', $admin->id)
        ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->orderBy('id')->limit(4)->get();
    [$ann, $ben, $viewer, $nobody] = $people;
    foreach ([$viewer, $nobody] as $u) { $u->syncRoles([]); $u->syncPermissions([]); }
    $viewer->givePermissionTo('equipment-view');
    $reg = app(PropertyRegister::class);

    echo "\n=== rooms ===\n";
    [$st] = $http($admin, 'POST', '/admin/equipment/places', ['name' => 'ZZ Computer lab', 'kind' => 'lab', 'keeper_id' => $ann->id]);
    $lab = Place::where('name', 'ZZ Computer lab')->first();
    check('a lab is added with its keeper', $lab && $lab->keeper_id === $ann->id, $st);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/places', ['name' => 'zz computer LAB', 'kind' => 'lab']);
    check('the same name twice is refused', str_contains($err, 'already a room'), $err);
    $library = Place::create(['name' => 'ZZ Library', 'kind' => 'library', 'status' => true]);
    $room = ClassRoom::where('status', 1)->first();
    if ($room) {
        $http($admin, 'POST', '/admin/equipment/places/from-classrooms', ['rooms' => [$room->id]]);
        $http($admin, 'POST', '/admin/equipment/places/from-classrooms', ['rooms' => [$room->id]]);
        check('a classroom of the timetable is taken over once', Place::where('class_room_id', $room->id)->count() === 1 || Place::where('name', $room->title)->count() === 1);
    }

    echo "\n=== adding ===\n";
    check('the kind gives the code', $reg->prefixFor('Laptops', 'x') === 'LAP' && $reg->prefixFor(null, 'Epson projector') === 'PRJ' && $reg->prefixFor('Zither', 'x') === 'ZIT' && $reg->prefixFor(null, '3') === 'ITM');
    $base = ['state' => 'active', 'category' => 'Zither'];
    [$st, , $err, $to] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ thing', 'how_many' => 30, 'place_id' => $lab->id, 'serials' => "SN-ZZ1\nSN-ZZ2", 'cost' => 350000, 'bought_on' => '2026-09-15', 'lendable' => 0, 'students_may_borrow' => 1]);
    $zit = Item::where('name', 'ZZ thing')->orderBy('id')->get();
    check('30 alike get 30 codes in order', $zit->count() === 30 && $zit->first()->code === 'ZIT-001' && $zit->last()->code === 'ZIT-030', $err);
    check('serial numbers go in order', $zit[0]->serial_number === 'SN-ZZ1' && $zit[1]->serial_number === 'SN-ZZ2' && $zit[2]->serial_number === null);
    check('what is not lent is not for students either', !$zit[0]->lendable && !$zit[0]->students_may_borrow);
    [$st, $html] = $http($admin, 'GET', $to);
    check('it then shows exactly the new ones', $st === 200 && substr_count($html, 'class="eq-pick"') === 30, $st);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ dup', 'serials' => 'sn-zz1']);
    check('a serial number already listed is refused', str_contains($err, 'ZIT-001') && !Item::where('name', 'ZZ dup')->exists(), $err);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ dup', 'code' => 'zit-029', 'how_many' => 3]);
    check('a run of codes that meets an old one adds none', str_contains($err, 'ZIT-029') && !Item::where('name', 'ZZ dup')->exists(), $err);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ dup', 'code' => 'ZITTER', 'how_many' => 3]);
    check('several from a code without a number is refused', str_contains($err, 'end with a number'), $err);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ dup', 'code' => $ann->staff_id]);
    check('somebody\'s staff ID is refused as a code', str_contains($err, 'ID number'), $err);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/items', $base + ['name' => 'ZZ dup', 'code' => 'AB/1 é']);
    check('a code a sticker cannot carry is refused', str_contains($err, 'cannot go on a sticker'), $err);
    $zit[29]->delete();
    check('the code of a removed item is not given again', $reg->codes(1, null, 'Zither', 'x') === ['ZIT-031']);

    echo "\n=== moving ===\n";
    $five = $zit->take(5);
    check('it answers to the room\'s keeper', $zit[0]->fresh()->answersFor()?->id === $ann->id);
    [$st, $html] = $http($admin, 'GET', '/admin/equipment/move?ids=' . $five->pluck('id')->implode(','));
    check('the move page shows the chosen ones first', $st === 200 && str_contains($html, 'ZIT-005') && !str_contains($html, 'ZIT-006') && $zit[0]->fresh()->place_id === $lab->id, $st);
    $http($admin, 'POST', '/admin/equipment/move', ['ids' => $five->pluck('id')->implode(','), 'place_id' => $library->id, 'keeper' => (string) $ben->id, 'reason' => 'New corner']);
    check('five move to the library, in Ben\'s care', Item::where('place_id', $library->id)->where('keeper_id', $ben->id)->count() === 5);
    check('each move is written down with both rooms', Move::whereIn('equipment_item_id', $five->pluck('id'))->where('from_place_id', $lab->id)->where('to_place_id', $library->id)->where('moved_by', $admin->id)->count() === 5);
    $http($admin, 'POST', '/admin/equipment/move', ['ids' => $five->pluck('id')->implode(','), 'place_id' => $library->id]);
    check('moving them where they are writes nothing', Move::whereIn('equipment_item_id', $five->pluck('id'))->count() === 5);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/move', ['ids' => (string) $zit[0]->id]);
    check('a move to nowhere is refused', $err !== '', $err);
    $http($admin, 'POST', '/admin/equipment/move', ['ids' => (string) $zit[0]->id, 'keeper' => 'none']);
    check('the item goes back to whoever looks after the room', $zit[0]->fresh()->keeper_id === null && $zit[0]->fresh()->place_id === $library->id);
    $edit = ['code' => 'ZIT-002', 'name' => 'ZZ thing', 'category' => 'Zither', 'state' => 'active', 'place_id' => $lab->id];
    $http($admin, 'PUT', '/admin/equipment/items/' . $zit[1]->id, $edit);
    check('a room changed on the form is in the history too', $zit[1]->fresh()->place_id === $lab->id && $zit[1]->moves()->count() === 2);
    [, , $err] = $http($admin, 'PUT', '/admin/equipment/places/' . $lab->id, ['name' => $lab->name, 'kind' => 'lab', 'status' => 0]);
    check('a room with items cannot be put out of use', str_contains($err, 'first') && $lab->fresh()->status, $err);
    $http($admin, 'DELETE', '/admin/equipment/places/' . $library->id);
    check('a room in the history cannot be removed', Place::whereKey($library->id)->exists());

    echo "\n=== lending ===\n";
    $desk = app(LoanDesk::class);
    check('a chair is not lent', refused(fn () => $desk->lend(['staff', $ben->id], $zit[5]->fresh(), ['due_at' => now()->addDay()], $admin->id), 'not lent out'));
    $zit[6]->update(['lendable' => true]);
    Loan::where('borrower_type', 'staff')->where('borrower_id', $ben->id)->delete();
    $loan = $desk->lend(['staff', $ben->id], $zit[6]->fresh(), ['due_at' => now()->addDay()], $admin->id);
    [, , $err] = $http($admin, 'POST', '/admin/equipment/repairs', ['item_id' => $zit[6]->id, 'problem' => 'x', 'sent_on' => today()->toDateString()]);
    check('what is signed out cannot go for repair', str_contains($err, 'signed out'), $err);
    [, , $err] = $http($admin, 'PUT', '/admin/equipment/items/' . $zit[6]->id, ['code' => 'ZIT-007', 'name' => 'ZZ thing', 'state' => 'retired', 'lendable' => 1]);
    check('nor be taken out of service', str_contains($err, 'signed out') && $zit[6]->fresh()->state === 'active', $err);

    echo "\n=== repairs ===\n";
    $http($admin, 'POST', '/admin/equipment/repairs', ['item_id' => $zit[7]->id, 'problem' => 'Black screen', 'sent_to' => 'Shop', 'sent_on' => today()->subDays(3)->toDateString(), 'expected_on' => today()->subDay()->toDateString()]);
    $rep = Repair::where('equipment_item_id', $zit[7]->id)->first();
    check('it goes for repair and is marked so', $rep && $zit[7]->fresh()->state === 'maintenance' && $rep->isLate());
    $http($admin, 'POST', '/admin/equipment/repairs', ['item_id' => $zit[7]->id, 'problem' => 'Again', 'sent_on' => today()->toDateString()]);
    check('not twice at once', Repair::where('equipment_item_id', $zit[7]->id)->count() === 1);
    [, , $err] = $http($admin, 'PUT', '/admin/equipment/items/' . $zit[7]->id, ['code' => 'ZIT-008', 'name' => 'ZZ thing', 'state' => 'active']);
    check('its state cannot be changed behind the repair', str_contains($err, 'away for repair'), $err);
    [, , $err] = $http($admin, 'POST', "/admin/equipment/repairs/{$rep->id}/finish", ['outcome' => 'fixed', 'finished_on' => today()->subDays(9)->toDateString()]);
    check('back before it went is refused', str_contains($err, 'before') && !$rep->fresh()->finished_on, $err);
    $http($admin, 'POST', "/admin/equipment/repairs/{$rep->id}/finish", ['outcome' => 'fixed', 'finished_on' => today()->toDateString(), 'cost' => 15000]);
    check('fixed: back in use, with what it cost', $zit[7]->fresh()->state === 'active' && (int) $rep->fresh()->cost === 15000);
    $http($admin, 'POST', "/admin/equipment/repairs/{$rep->id}/finish", ['outcome' => 'beyond_repair', 'finished_on' => today()->toDateString()]);
    check('a closed repair cannot be closed again', $rep->fresh()->outcome === 'fixed' && $zit[7]->fresh()->state === 'active');
    $r2 = $reg->sendForRepair($zit[8]->fresh(), ['problem' => 'Burnt', 'sent_on' => today()->toDateString()], $admin->id);
    $http($admin, 'POST', "/admin/equipment/repairs/{$r2->id}/finish", ['outcome' => 'beyond_repair', 'finished_on' => today()->toDateString()]);
    check('beyond repair: out of service', $zit[8]->fresh()->state === 'retired');

    echo "\n=== the Excel list ===\n";
    [$st, $body] = $http($admin, 'GET', '/admin/equipment/import/empty-file');
    $f = storage_path('app/zz-template-' . uniqid() . '.xlsx'); $made[] = $f; file_put_contents($f, $body);
    $read = app(PropertyImport::class)->read($f);
    check('the empty file opens, and its example line is not an item', $st === 200 && $read['items'] === 0 && count($read['problems']) === 1 && !$read['lines'], json_encode($read['problems']));
    $good = [
        ['name' => 'ZZ imported chair', 'category' => 'Zchair', 'quantity' => 40, 'place' => 'ZZ New hall', 'cost' => '15 000'],
        ['name' => 'ZZ imported microscope', 'category' => 'Zmicro', 'code' => 'ZMC-7', 'place' => 'zz computer lab', 'keeper' => $ben->staff_id, 'serial_number' => 'IMP-1', 'condition' => 'Worn', 'bought_on' => '03/02/2025', 'cost' => '350,000 FCFA', 'lendable' => 'YES', 'students_may_borrow' => 'oui', 'accessories' => 'Case, Lamp'],
        ['name' => 'ZZ imported chair', 'category' => 'Zchair', 'quantity' => 2],
    ];
    $made[] = $f = $sheet($good);
    $before = Item::count();
    [$st, $html] = $http($admin, 'POST', '/admin/equipment/import/check', [], ['file' => $upload($f)]);
    preg_match('/name="token" value="([^"]+)"/', $html, $m);
    check('checking shows 43 items and the new room, and saves nothing', $st === 200 && isset($m[1]) && str_contains($html, '43 items will be added') && str_contains($html, 'ZZ New hall') && Item::count() === $before && !Place::where('name', 'ZZ New hall')->exists(), $st);
    $http($viewer, 'POST', '/admin/equipment/import/save', ['token' => $m[1] ?? '']);
    check('somebody without the right cannot confirm it', Item::count() === $before);
    $http($admin, 'POST', '/admin/equipment/import/save', ['token' => $m[1] ?? '']);
    check('confirming adds all 43', Item::count() === $before + 43, Item::count() - $before);
    $http($admin, 'POST', '/admin/equipment/import/save', ['token' => $m[1] ?? '']);
    check('pressing it twice adds nothing more', Item::count() === $before + 43);
    $mic = Item::where('code', 'ZMC-7')->first();
    check('a line is read right: room, person, date, money, yes', $mic && $mic->place_id === $lab->id && $mic->keeper_id === $ben->id && $mic->bought_on->format('Y-m-d') === '2025-02-03' && (int) $mic->cost === 350000 && $mic->lendable && $mic->students_may_borrow && $mic->accessories === ['Case', 'Lamp'] && $mic->condition === 'worn');
    $codes = Item::where('category', 'Zchair')->pluck('code');
    check('two lines of the same kind go on counting', $codes->unique()->count() === 42 && $codes->contains('CHR-042'), $codes->last());
    $bad = [
        ['name' => 'ZZ bad', 'quantity' => 'many'], ['category' => 'No name'], ['name' => 'ZZ bad', 'keeper' => 'NOPE-99'], ['name' => 'ZZ bad', 'bought_on' => '31/02/2025'],
        ['name' => 'ZZ bad', 'cost' => 'cheap'], ['name' => 'ZZ bad', 'serial_number' => 'IMP-1'], ['name' => 'ZZ bad', 'code' => 'ZMC-7'], ['name' => 'ZZ bad', 'quantity' => 3, 'serial_number' => 'Q'],
        ['name' => 'ZZ bad', 'lendable' => 'perhaps'], ['name' => 'ZZ bad', 'desk' => 'No such desk'], ['name' => 'ZZ fine'],
    ];
    $made[] = $f = $sheet($bad);
    [$st, $html] = $http($admin, 'POST', '/admin/equipment/import/check', [], ['file' => $upload($f)]);
    $rows = collect(app(PropertyImport::class)->read($sheetAgain = $made[] = $sheet($bad))['problems'])->pluck('row')->unique()->values()->all();
    check('every wrong line is named, the right one is not', $rows === range(2, 11), json_encode($rows));
    check('a file with a mistake cannot be confirmed', $st === 200 && !str_contains($html, 'name="token"') && str_contains($html, 'Nothing was added') && !Item::where('name', 'ZZ fine')->exists());
    $made[] = $f = storage_path('app/zz-not-excel-' . uniqid() . '.csv'); file_put_contents($f, "just,words\n1,2\n");
    [$st, $html] = $http($admin, 'POST', '/admin/equipment/import/check', [], ['file' => new Illuminate\Http\UploadedFile($f, 'x.csv', null, null, true)]);
    check('a file with other columns is explained', $st === 200 && str_contains($html, 'There is no column called'), $st);

    echo "\n=== the list as a file ===\n";
    $evil = $reg->add(['name' => '=1+1', 'category' => 'Zevil', 'state' => 'active', 'lendable' => false], 1, null, [], $admin->id)->first();
    [$st, $body] = $http($viewer, 'GET', '/admin/equipment/items/export?kind=Zevil');
    $made[] = $f = storage_path('app/zz-export-' . uniqid() . '.xlsx'); file_put_contents($f, $body);
    $x = IOFactory::load($f)->getActiveSheet();
    check('it follows the filter; a name is never a formula; no costs for a viewer', $x->getHighestRow() === 2 && $x->getCell('B2')->getDataType() === 's' && $x->getHighestColumn() === 'M', $x->getHighestColumn());
    [$st, $body] = $http($admin, 'GET', '/admin/equipment/items/export?kind=Zmicro'); file_put_contents($f, $body);
    check('the manager gets the cost', (int) IOFactory::load($f)->getActiveSheet()->getCell('N2')->getValue() === 350000);

    echo "\n=== the asset register ===\n";
    $cat = FixedAssetCategory::create(['name' => 'ZZ computers', 'depreciation_method' => 'straight_line', 'useful_life_years' => 4, 'is_active' => true, 'created_by' => $admin->id]);
    $ids = $zit->slice(10, 3)->pluck('id')->implode(',');
    [$st, $html] = $http($admin, 'GET', '/admin/fixed-assets/create?property=' . $ids);
    check('the form opens filled from the items', $st === 200 && str_contains($html, 'ZZ thing x 3') && str_contains($html, 'value="1050000"') && str_contains($html, '2026-09-15'), $st);
    [$st, , $err] = $http($admin, 'POST', '/admin/fixed-assets', ['property' => $ids, 'name' => 'ZZ things', 'category_id' => $cat->id, 'acquisition_date' => '2026-09-15', 'acquisition_cost' => 1050000, 'salvage_value' => 0, 'useful_life_years' => 4, 'depreciation_method' => 'straight_line', 'depreciation_start_date' => '', 'vendor' => 'ZZ shop', 'warranty_expiry_date' => '2027-09-15']);
    $asset = FixedAsset::where('name', 'ZZ things')->first();
    check('the asset form saves (years, warranty, seller)', $asset && $asset->useful_life_months === 48 && str_contains((string) $asset->notes, 'ZZ shop') && $asset->warranty_expiry, $err);
    check('the three items carry the entry, and no payment was recorded', $asset && Item::where('fixed_asset_id', $asset->id)->count() === 3 && JournalEntry::count() === $journals);
    $one = $zit[14]->fresh(); $a1 = $asset->replicate(['asset_code']); $a1->asset_code = 'ZZ-A1'; $a1->custodian_id = null; $a1->save(); $one->update(['fixed_asset_id' => $a1->id]);
    $reg->move(collect([$one]), ['place_id' => $library->id, 'keeper_id' => $ben->id], null, $admin->id);
    check('an entry for one item follows it to its new room', $a1->fresh()->location === 'ZZ Library' && (int) $a1->fresh()->custodian_id === $ben->id);
    $http($admin, 'PUT', '/admin/fixed-assets/' . $a1->id, ['name' => 'ZZ things 2', 'category_id' => $cat->id, 'location' => 'ZZ Library']);
    check('changing an asset no longer wipes who keeps it', $a1->fresh()->name === 'ZZ things 2' && (int) $a1->fresh()->custodian_id === $ben->id);

    echo "\n=== pages, guides and rights ===\n";
    $gets = ['', '/guide', '/items', '/items/create', "/items/{$zit[0]->id}/edit", "/history/item/{$zit[0]->id}", "/history/item/{$zit[7]->id}", '/places', "/places/{$lab->id}", "/places/{$lab->id}/edit", "/places/{$lab->id}/sheet",
        '/repairs', "/repairs/new?item={$zit[9]->id}", '/import', '/out-now', '/desk', '/settings', '/items?missing=place', '/items?missing=keeper', '/items?missing=warranty', "/items/stickers?ids={$zit[0]->id}", '/items?place=' . $lab->id . '&q=zit'];
    $wrong = [];
    foreach ($gets as $g) { [$st, $html] = $http($admin, 'GET', '/admin/equipment' . $g); if ($st !== 200 || preg_match('/Undefined|Whoops|ErrorException/', $html)) { $wrong[] = "$g $st"; } }
    check(count($gets) . ' pages open for a manager', !$wrong, implode(', ', $wrong));
    $open = ['', '/guide', '/items', '/items/export', '/places', "/places/{$lab->id}", '/repairs', '/out-now', "/history/item/{$zit[0]->id}"];
    $shut = ['/items/create', "/items/{$zit[0]->id}/edit", '/import', '/import/empty-file', '/move?ids=1', '/repairs/new', "/places/{$lab->id}/edit", '/settings', '/desk', '/items/stickers'];
    $wrong = [];
    foreach ($open as $g) { [$st] = $http($viewer, 'GET', '/admin/equipment' . $g); if ($st !== 200) { $wrong[] = "$g $st"; } }
    foreach ($shut as $g) { [$st] = $http($viewer, 'GET', '/admin/equipment' . $g); if ($st === 200) { $wrong[] = "$g open"; } }
    foreach (array_merge($open, $shut) as $g) { [$st] = $http($nobody, 'GET', '/admin/equipment' . $g); if ($st === 200) { $wrong[] = "$g open to nobody"; } }
    check('someone who may only look sees, and changes nothing; others see nothing', !$wrong, implode(', ', $wrong));
    [, $html] = $http($viewer, 'GET', "/admin/equipment/history/item/{$zit[0]->id}");
    check('a viewer does not see the cost', !str_contains($html, '350,000'));
    $topics = PropertyGuide::topics();
    $wrong = [];
    foreach ($topics as $k => $t) { if ($k === 'list') { continue; } [$st] = $http($admin, 'GET', parse_url(route($t['to']), PHP_URL_PATH)); if ($st !== 200 || count($t['steps']) < 2) { $wrong[] = $k; } }
    check('every guide leads to a page that opens', !$wrong, implode(',', $wrong));
    [, $html] = $http($viewer, 'GET', '/admin/equipment/guide');
    check('the guide shows only what the person may do', str_contains($html, 'id="find"') && !str_contains($html, 'id="import"') && !str_contains($html, 'id="lend"'));
    foreach (['/items/create' => 'add', '/places' => 'rooms', '/import' => 'import', '/repairs' => 'repair', '/desk' => 'lend', '/out-now' => 'late', '/settings' => 'desks', '/items' => 'list', '/move?ids=' . $zit[0]->id => 'move'] as $g => $k) {
        [, $html] = $http($admin, 'GET', '/admin/equipment' . $g);
        if (!str_contains($html, 'data-eq-help="' . $k . '"')) { check("the guide box is on $g", false); }
    }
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
