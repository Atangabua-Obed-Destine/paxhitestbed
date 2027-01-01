<?php
/**
 * Clearance of people who leave, the yearly check of a room, and the property
 * reports: what is listed, who sees amounts, who may decide, and what changes
 * between a check and its approval. Rolled back.
 *
 *   php scripts/clearance_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{Clearance, Department, Fee, FeesCategory, HostelMember, IssueReturn, LibraryMember, Student, StudentEnroll};
use App\Models\Equipment\{Check, CheckLine, Desk, Item, Loan, Place, Repair};
use App\Models\Shop\{Event, Sheet, Till};
use App\Models\Supply\{Movement, Supply};
use App\Services\Activity\StaffActivity;
use App\Services\Clearance\Clearances;
use App\Services\{DeleteGuard};
use App\Services\Equipment\{DeskRefusal, LoanDesk, PropertyReports, RoomChecks};
use App\Services\Supply\SupplyStore;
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
$http = function ($who, string $method, string $uri, array $data = [], bool $json = false) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout();
    app('session.store')->flush(); app('session.store')->start();
    if ($who) { Auth::guard('web')->login($who); }
    $r = Illuminate\Http\Request::create($uri, $method, $data);
    $r->headers->set('Accept', $json ? 'application/json' : 'text/html');
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    ob_start(); $res instanceof Symfony\Component\HttpFoundation\StreamedResponse ? $res->sendContent() : print $res->getContent();
    $body = ob_get_clean();
    $errors = app('session.store')->get('errors');
    return [$res->getStatusCode(), $body, $errors ? implode(' | ', collect($errors->getBags())->flatMap(fn ($b) => $b->all())->all()) : '', (string) $res->headers->get('Location')];
};

DB::beginTransaction();
try {
    $boss = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    $people = User::where('status', '1')->where('id', '<>', $boss->id)->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->orderBy('id')->limit(7)->get();
    [$office, $chief, $deskman, $owner, $viewer, $nobody, $leaver] = $people;
    foreach ($people as $p) { $p->syncRoles([]); $p->syncPermissions([]); }
    $office->givePermissionTo('clearance-give'); $chief->givePermissionTo('clearance-manage', 'clearance-view'); $viewer->givePermissionTo('clearance-view', 'equipment-view');
    $deskman->givePermissionTo('equipment-desk'); $owner->givePermissionTo('equipment-manage', 'equipment-desk');
    $cl = app(Clearances::class); $rc = app(RoomChecks::class); $ld = app(LoanDesk::class);
    Auth::guard('web')->login($boss);
    $desk = Desk::first() ?? Desk::create(['name' => 'ZZ Desk', 'status' => true]);
    $labA = Place::create(['name' => 'ZZ Lab A', 'kind' => 'lab', 'status' => true]); $labB = Place::create(['name' => 'ZZ Lab B', 'kind' => 'lab', 'status' => true]);
    $item = fn (string $code, $place, array $more = []) => Item::create($more + ['code' => $code, 'name' => "Thing $code", 'category' => 'ZZkind', 'state' => 'active', 'condition' => 'good', 'place_id' => $place?->id, 'desk_id' => $desk->id, 'students_may_borrow' => true, 'cost' => 1000]);
    $loan = fn (Item $i, string $type, int $id, array $more = []) => Loan::create($more + ['equipment_item_id' => $i->id, 'borrower_type' => $type, 'borrower_id' => $id, 'purpose' => 'self', 'desk_id' => $desk->id, 'lent_at' => now()->subHour(), 'due_at' => now()->addDay(), 'lent_by' => $deskman->id, 'accessories_out' => [], 'status' => 'out']);

    echo "\nA person with nothing\n";
    // A student whose fees and library are clean, found in the copy.
    $mary = null;
    foreach (StudentEnroll::where('status', 1)->latest('id')->limit(200)->get()->unique('student_id') as $e) { $m = ['student', $e->student_id]; if ($e->student && $cl->open($m)->isEmpty()) { $mary = $e->student; break; } }
    if (!$mary) { $mary = StudentEnroll::where('status', 1)->latest('id')->first()->student; Loan::of(['student', $mary->id])->delete(); Sheet::of(['student', $mary->id])->delete(); IssueReturn::whereIn('member_id', LibraryMember::where('memberable_type', Student::class)->where('memberable_id', $mary->id)->pluck('id'))->delete(); DB::table('fees')->whereIn('student_enroll_id', $mary->studentEnrolls()->pluck('id'))->update(['status' => 1]); HostelMember::where('hostelable_id', $mary->id)->update(['status' => 0]); }
    $M = ['student', $mary->id]; $U = "/admin/equipment/clearance/student/{$mary->id}";
    check('the list is empty', $cl->open($M)->isEmpty(), json_encode($cl->open($M)->pluck('what')));
    [$code, $body] = $http($office, 'GET', $U); check('page opens and offers the clearance', $code === 200 && str_contains($body, 'Give the clearance') && str_contains($body, 'Nothing left'), $code);
    [$code, $body] = $http($viewer, 'GET', $U); check('somebody who may only look has no form', $code === 200 && !str_contains($body, 'id="cl"'));
    [$code] = $http($viewer, 'POST', $U, ['reason' => 'graduated']); check('and cannot send it', $code === 403);
    [$code] = $http($nobody, 'GET', $U); check('without the right: closed', $code === 403);
    [$code] = $http($nobody, 'GET', '/admin/equipment/clearance'); check('the list too', $code === 403);
    [, , $err] = $http($office, 'POST', $U, ['reason' => 'nonsense']); check('a reason from the list is needed', $err !== '');
    [, , $err] = $http($office, 'POST', $U, ['reason' => 'ended']); check('a staff reason does not fit a student', $err !== '');

    echo "\nEverything a student can still have\n";
    $a1 = $item('ZZA-1', $labA); $a2 = $item('ZZA-2', $labA); $a3 = $item('ZZA-3', $labA); $a4 = $item('ZZA-4', $labA, ['state' => 'lost']);
    $l1 = $loan($a1, 'student', $mary->id);
    $l2 = $loan($a2, 'student', $mary->id, ['status' => 'returned', 'returned_at' => now(), 'return_condition' => 'damaged', 'follow_up' => true]);
    $l3 = $loan($a4, 'student', $mary->id, ['status' => 'lost', 'lost_at' => now()]);
    check('borrowed, damaged and lost are three lines', $cl->open($M)->pluck('key')->sort()->values()->all() === ['follow', 'loan', 'lost'], json_encode($cl->open($M)->pluck('key')));
    $l3->update(['charge_amount' => 7500, 'charged_at' => now(), 'charged_by' => $deskman->id]);
    $row = $cl->open($M)->firstWhere('key', 'charge'); check('once charged it is money to pay', $row && $row['amount'] === 7500.0 && !$cl->open($M)->firstWhere('key', 'lost'));
    $member = LibraryMember::where('memberable_type', Student::class)->where('memberable_id', $mary->id)->first() ?? LibraryMember::create(['memberable_type' => Student::class, 'memberable_id' => $mary->id, 'library_id' => 'ZZLIB1', 'date' => today(), 'status' => 1]);
    $book = DB::table('books')->value('id');
    if ($book) { $b = IssueReturn::create(['member_id' => $member->id, 'book_id' => $book, 'issue_date' => today()->subDays(5), 'due_date' => today()->addDays(5), 'status' => 1]); }
    check('a library book, even when not late', !$book || $cl->open($M)->contains('key', 'book'));
    $event = Event::create(['name' => 'ZZ Day', 'held_on' => today()]);
    $sheet = Sheet::create(['once' => (string) Str::uuid(), 'event_id' => $event->id, 'place_id' => $labA->id, 'holder_type' => 'student', 'holder_id' => $mary->id, 'due_on' => today(), 'state' => 'owes', 'owed' => 3000, 'given_by' => $deskman->id]);
    check('items taken to sell, with the money', $cl->open($M)->firstWhere('key', 'sheet')['amount'] === 3000.0);
    $roomId = DB::table('hostel_rooms')->value('id');
    if ($roomId) { $bed = HostelMember::create(['hostelable_type' => Student::class, 'hostelable_id' => $mary->id, 'hostel_room_id' => $roomId, 'start_date' => today(), 'status' => 1]); }
    check('a hostel room', !$roomId || $cl->open($M)->contains('key', 'hostel'));
    $enrol = $mary->studentEnrolls()->latest('id')->first();
    $fee = Fee::create(['student_enroll_id' => $enrol->id, 'category_id' => FeesCategory::where('status', 1)->value('id'), 'fee_amount' => 123456, 'paid_amount' => 0, 'fine_amount' => 0, 'discount_amount' => 0, 'assign_date' => today(), 'due_date' => today()->addMonth(), 'status' => 0]);
    $row = $cl->open($M)->firstWhere('key', 'fees'); check('school fees not yet due count as well', $row && $row['amount'] >= 123456, json_encode($row));
    [$code, $body] = $http($office, 'GET', $U);
    check('the office sees that fees are left, not how much', $code === 200 && str_contains($body, 'School fees') && !str_contains($body, number_format($row['amount'])));
    check('and is told who can let them go', str_contains($body, 'Only the person who manages clearances') && !str_contains($body, 'id="cl"'));
    $office->givePermissionTo('fees-student-due'); [, $body] = $http($office->fresh(), 'GET', $U); check('with a fee right the amount is there', str_contains($body, number_format($row['amount']))); $office->revokePermissionTo('fees-student-due');
    check('"Settle" only leads where the person may go', !str_contains($body, 'equipment/desk"') && str_contains($http($deskman->givePermissionTo('clearance-view'), 'GET', $U)[1], '/admin/equipment/desk'));
    $n = Clearance::count();
    check('not given while things are open', refused(fn () => $cl->give($M, 'graduated', null, 'I insist on it', $office->fresh()), 'still'));
    check('the manager has to say why', refused(fn () => $cl->give($M, 'graduated', null, '', $chief), 'Say why'));
    check('nothing was written', Clearance::count() === $n);
    [, , $err, $to] = $http($chief, 'POST', $U, ['reason' => 'graduated', 'because' => 'Parents pay on Monday']);
    $c = Clearance::latest('id')->first(); check('the manager lets them go, with the list kept', Clearance::count() === $n + 1 && count($c->left_open) === $cl->open($M)->count() && $c->allowed_because === 'Parents pay on Monday' && $c->given_by === $chief->id, $err);
    [$code, $body] = $http($office, 'GET', "/admin/equipment/clearance/paper/{$c->id}");
    check('the paper lists what is open, without the fee amount', $code === 200 && str_contains($body, 'ZZA-1') && str_contains($body, 'Something is left to pay') && !str_contains($body, number_format($row['amount'])) && str_contains($body, 'Parents pay on Monday') && !str_contains($body, 'is free to leave'));
    check('a second one is refused', refused(fn () => $cl->give($M, 'graduated', null, 'again please', $chief), 'Already cleared'));
    check('they are on the list of people gone with things', collect($cl->goneWithThings())->contains(fn ($g) => $g['member'] === $M && $g['cleared'] && count($g['things']) >= 3));
    [$code] = $http($office, 'POST', "/admin/equipment/clearance/undo/{$c->id}", ['why' => 'A mistake']); check('only the manager cancels', $code === 403);
    [, , $err] = $http($chief, 'POST', "/admin/equipment/clearance/undo/{$c->id}", ['why' => '']); check('with a reason', $err !== '' && !$c->fresh()->undone_at);
    $http($chief, 'POST', "/admin/equipment/clearance/undo/{$c->id}", ['why' => 'Wrong person']); check('cancelled', $c->fresh()->undone_at && $c->fresh()->undone_by === $chief->id);
    check('the paper says so', str_contains($http($office, 'GET', "/admin/equipment/clearance/paper/{$c->id}")[1], 'CANCELLED'));
    check('not twice', refused(fn () => $cl->undo($c, 'Wrong person', $chief), 'already cancelled'));

    echo "\nSettled where it belongs, the list empties by itself\n";
    $l1->update(['status' => 'returned', 'returned_at' => now()]); $ld->clearFollowUp($l2, 'Cable replaced', $deskman->id); $ld->dropCharge($l3, 'Old item'); $fee->delete(); $sheet->update(['state' => 'done', 'owed' => 0]);
    $book && $b->update(['status' => 2, 'return_date' => today()]); $roomId && $bed->update(['status' => 0]);
    check('nothing left', $cl->open($M)->isEmpty(), json_encode($cl->open($M)->pluck('key')));
    [, , $err] = $http($office, 'POST', $U, ['reason' => 'graduated', 'note' => 'Came with her card']);
    $c = Clearance::latest('id')->first(); check('the office gives the clearance', $c->given_by === $office->id && !$c->left_open && !$c->undone_at, $err);
    [, $body] = $http($office, 'GET', "/admin/equipment/clearance/paper/{$c->id}"); check('the paper says free to leave', str_contains($body, 'is free to leave') && str_contains($body, $c->number()) && str_contains($body, 'Came with her card'));
    DB::table('clearances')->where('id', $c->id)->update(['created_at' => now()->subDays(40)]);
    check('after a month a new one can be given (a graduate who came back)', $cl->give($M, 'left', null, null, $office)->id > $c->id);
    check('a student with a clearance is not removed', str_contains(json_encode(app(DeleteGuard::class)->holds($mary)), 'clearance'));

    echo "\nFinding people\n";
    $matricule = $enrol->matricule ?: $mary->student_id;
    [$code, , , $to] = $http($office, 'GET', '/admin/equipment/clearance?q=' . urlencode($matricule)); check('the matricule opens the person at once', $code === 302 && str_ends_with($to, $U), $to);
    DB::table('students')->where('id', $mary->id)->update(['first_name' => 'Zzmary', 'last_name' => 'Qqtest', 'status' => 2]);
    [$code, , , $to] = $http($office, 'GET', '/admin/equipment/clearance?q=' . urlencode('qqtest zzmary')); check('by name, also after they left', $code === 302 && str_ends_with($to, $U), $to);
    [$code, $body] = $http($office, 'GET', '/admin/equipment/clearance?q=Xqzv'); check('nobody: said plainly', $code === 200 && str_contains($body, 'Nobody found'));
    [$code] = $http($office, 'GET', '/admin/equipment/clearance/student/99999999'); check('unknown person: 404', $code === 404);

    echo "\nStaff\n";
    $L = ['staff', $leaver->id]; $labB->update(['keeper_id' => $leaver->id]); $b1 = $item('ZZB-1', $labB, ['keeper_id' => $leaver->id]);
    $till = Till::create(['seller_id' => $leaver->id, 'open_for' => $leaver->id, 'place_id' => $labA->id, 'state' => 'open', 'opened_at' => now(), 'opening_change' => 0]);
    $keys = $cl->open($L)->pluck('key'); check('room, item and till', $keys->contains('room') && $keys->contains('keeps') && $keys->contains('till'), $keys->implode(','));
    \App\Models\StaffLoan::create(['user_id' => $leaver->id, 'kind' => 'advance', 'title' => 'ZZ', 'amount' => 654321, 'instalment' => 50000, 'start_month' => today()->startOfMonth(), 'given_on' => today(), 'status' => 'active']);
    [, $body] = $http($office, 'GET', "/admin/equipment/clearance/staff/{$leaver->id}"); check('an advance shows, without the amount', str_contains($body, 'Loan or salary advance') && !str_contains($body, '654,321'));
    check('nobody clears themselves', refused(fn () => $cl->give(['staff', $chief->id], 'left', null, 'I am leaving', $chief), 'Somebody else'));
    check('the items link shows that person\'s items', str_contains($http($owner, 'GET', "/admin/equipment/items?keeper={$leaver->id}")[1], 'ZZB-1') && !str_contains($http($owner, 'GET', "/admin/equipment/items?keeper={$leaver->id}")[1], 'ZZA-1'));
    DB::table('users')->where('id', $leaver->id)->update(['status' => 0]);
    check('staff who already left with a room are listed', collect($cl->goneWithThings())->contains(fn ($g) => $g['member'] === $L));
    DB::table('users')->where('id', $leaver->id)->update(['status' => 1]); $till->update(['state' => 'received', 'open_for' => null]); $labB->update(['keeper_id' => null]); $b1->update(['keeper_id' => null]);

    echo "\nChecking a room\n";
    $a5 = $item('ZZA-5', $labA); $a6 = $item('ZZA-6', $labA); $b2 = $item('ZZB-2', $labB); $loan($a5, 'staff', $nobody->id);
    Repair::create(['equipment_item_id' => $a6->id, 'problem' => 'Broken', 'sent_to' => 'ZZ Technician', 'sent_on' => today(), 'opened_by' => $owner->id]); $a6->update(['state' => 'maintenance']);
    [$code] = $http($viewer, 'POST', '/admin/equipment/checks', ['place_id' => $labA->id]); check('looking is not checking', $code === 403);
    [, , $err, $to] = $http($deskman, 'POST', '/admin/equipment/checks', ['place_id' => $labA->id]); $k = Check::latest('id')->first();
    check('started with what the room should hold', $k->place_id === $labA->id && $k->lines()->count() === 5, $err . $k->lines()->count());
    check('not two at once', refused(fn () => $rc->start($labA->id, $owner->id), 'already going on'));
    $K = "/admin/equipment/checks/{$k->id}"; $scan = fn ($c, $who = null) => $http($who ?: $deskman, 'POST', "$K/scan", ['code' => $c], true);
    [$code, $body] = $scan('zza-1'); $j = json_decode($body, true); check('a sticker is seen', $code === 200 && $j['line']['seen'] && $j['line']['listed'], $body);
    $scan('ZZA-1'); check('twice is once', $k->lines()->whereNotNull('seen_at')->count() === 1);
    [$code, $body] = $scan('ZZB-2'); $j = json_decode($body, true); check('from another room: told where it belongs', !$j['line']['listed'] && str_contains($j['line']['where'], 'ZZ Lab B'), $body);
    [$code, $body] = $scan('NO-SUCH-9'); check('unknown code', $code === 404 && str_contains($body, 'No item carries this code'));
    [$code, $body] = $scan($matricule); check('an ID card is not an item', $code === 404 && str_contains($body, 'ID card'), $body);
    $scan('ZZA-4'); check('a lost item turns up, and it says who lost it', str_contains($rc->whereabouts($k, $k->lines()->with('item.place')->get())[$a4->id][1], 'lost by'));
    $line = $k->lines()->where('equipment_item_id', $a2->id)->first();
    [$code, $body] = $http($deskman, 'POST', "$K/lines/{$line->id}/condition", ['condition' => 'poor'], true); check('no condition for something not seen', $code === 422);
    $http($deskman, 'POST', "$K/lines/{$line->id}", ['seen' => true], true); $http($deskman, 'POST', "$K/lines/{$line->id}/condition", ['condition' => 'poor'], true);
    check('by hand, with its condition', $line->fresh()->seen_at && $line->fresh()->condition === 'poor' && $a2->fresh()->condition === 'good');
    $x = $k->lines()->where('equipment_item_id', $b2->id)->first(); $http($deskman, 'POST', "$K/lines/{$x->id}", ['seen' => false], true); check('a wrong scan disappears', !CheckLine::find($x->id)); $scan('ZZB-2');
    [$code] = $http($deskman, 'POST', "/admin/equipment/checks/999999/lines/{$line->id}", ['seen' => true], true); check('a line of another check: 404', $code === 404);
    [$code, $body] = $http($deskman, 'GET', $K); check('the page shows it all', $code === 200 && str_contains($body, 'ZZ Technician') && str_contains($body, 'hand it in'), $code . ' ' . substr(strip_tags($body), 0, 300));
    [$code, $body] = $http($viewer, 'GET', $K); check('others see that it is going on', $code === 200 && str_contains($body, 'still being checked') && !str_contains($body, 'rc-code'));
    $http($deskman, 'POST', "$K/hand-in", ['note' => 'Window broken']); $k->refresh();
    $res = $k->lines()->get()->keyBy('equipment_item_id')->map->result;
    check('handed in and sorted', $k->state === 'waiting' && $res[$a1->id] === 'seen' && $res[$a2->id] === 'seen' && $res[$a3->id] === 'missing' && $res[$a5->id] === 'away' && $res[$a6->id] === 'away' && $res[$b2->id] === 'extra' && $res[$a4->id] === 'extra', $res->toJson());
    check('nothing has changed yet', $a3->fresh()->state === 'active' && (int) $b2->fresh()->place_id === $labB->id);
    [$code, $body] = $scan('ZZA-3'); check('no more scanning', $code === 422);
    $owner = $owner->fresh(); check('the manager is told', str_contains(json_encode(app(StaffActivity::class)->items($owner)), 'room check'));
    [$code] = $http($deskman, 'POST', "$K/decide", ['answer' => 'yes']); check('the desk does not approve', $code === 403);
    $k->update(['counted_by' => $owner->id]); check('nobody approves their own', refused(fn () => $rc->decide($k, $owner, true, [], null), 'Somebody else')); $k->update(['counted_by' => $deskman->id]);
    [, , $err] = $http($owner, 'POST', "$K/decide", ['answer' => 'no']); check('refusing needs a reason', $err !== '' && $k->fresh()->state === 'waiting');
    $id = fn ($i) => $k->lines()->where('equipment_item_id', $i->id)->value('id');
    [$code, $body] = $http($owner, 'GET', $K); check('the page to approve', $code === 200 && str_contains($body, 'Mark as lost') && str_contains($body, 'It stays in this room now') && str_contains($body, 'Window broken'));
    [, , $err] = $http($owner, 'POST', "$K/decide", ['answer' => 'yes', 'actions' => [$id($a3) => 'lost', $id($b2) => 'moved', $id($a4) => 'moved']]);
    check('missing is lost', $a3->fresh()->state === 'lost', $err); check('the other room\'s item moved, with its history', (int) $b2->fresh()->place_id === $labA->id && $b2->moves()->latest('id')->first()->reason !== null);
    check('the lost one is in use again', $a4->fresh()->state === 'active' && (int) $a4->fresh()->place_id === $labA->id); check('the condition is written', $a2->fresh()->condition === 'poor');
    check('what was lent stays lent', $a5->fresh()->state === 'active' && $a6->fresh()->state === 'maintenance'); check('not twice', refused(fn () => $rc->decide($k, $owner, true, [], null), 'already answered'));
    [$code, $body] = $http($viewer, 'GET', $K); check('the result can be read later', $code === 200 && str_contains($body, 'Marked as lost') && !str_contains($body, 'name="actions'));
    check('the room shows when it was checked', str_contains($http($viewer, 'GET', "/admin/equipment/places/{$labA->id}")[1], 'last checked ' . today()->format('d/m/Y'))); check('and the item where it was seen', str_contains($http($viewer, 'GET', "/admin/equipment/history/item/{$b2->id}")[1], 'Last seen in a room check'), $http($viewer, 'GET', "/admin/equipment/history/item/{$b2->id}")[0]);
    [$code] = $http($owner, 'DELETE', "/admin/equipment/places/{$labA->id}"); check('a checked room is not removed', Place::whereKey($labA->id)->exists());

    echo "\nThings that change between the check and the approval\n";
    $k = $rc->start($labA->id, $deskman->id); foreach ([$a1, $a2] as $i) { $rc->see($k, $i, $deskman->id); } $rc->handIn($k, null);
    $loan($a4, 'staff', $nobody->id); $acts = $k->lines()->pluck('id', 'equipment_item_id')->map(fn () => 'lost'); $acts = $k->lines()->pluck('id')->mapWithKeys(fn ($i) => [$i => 'lost'])->all();
    $rc->decide($k, $owner, true, $acts, null);
    check('lent since: not marked as lost', $a4->fresh()->state === 'active' && $k->lines()->where('equipment_item_id', $a4->id)->value('action') === 'changed'); check('a seen item is never lost, whatever is sent', $a1->fresh()->state === 'active');
    $k = $rc->start($labB->id, $deskman->id); check('nothing seen needs a word', refused(fn () => $rc->handIn($k, ''), 'did not see')); $rc->drop($k); check('dropped without a trace', !Check::find($k->id));
    $k = $rc->start($labB->id, $deskman->id); $rc->see($k, $b1, $deskman->id); $rc->handIn($k, null); $rc->decide($k, $owner, false, [], 'Look again'); check('refused: may start again', $rc->start($labB->id, $deskman->id)->id > $k->id);

    echo "\nReports\n";
    $r = app(PropertyReports::class); $from = today()->subYear(); $to = today()->endOfDay();
    [$kinds, $rooms] = $r->property($from, $to, $owner); $z = collect($kinds['rows'])->firstWhere(0, 'ZZkind');
    $real = fn ($s) => Item::where('category', 'ZZkind')->where('state', $s)->count(); check('by kind', $z[1] === $real('active') && $z[2] === $real('maintenance') && $z[3] === $real('lost'), json_encode($z));
    check('the rooms add up to everything the school has', $rooms['total'][3] === Item::held()->count(), $rooms['total'][3] . '/' . Item::held()->count());
    check('cost: both tables agree', $kinds['total'][5] === $rooms['total'][4], $kinds['total'][5] . '/' . $rooms['total'][4]);
    check('no cost for those who only look', count($r->property($from, $to, $viewer)[0]['head']) === 5);
    $lost = collect($r->events($from, $to, $owner)[0]['rows']); check('lost: by a borrower and by a check', $lost->contains(1, 'ZZA-4') && $lost->contains(1, 'ZZA-3'));
    check('lent', collect($r->events($from, $to, $owner)[2]['rows'])->contains(0, 'ZZA-1'));
    $dep = Department::first() ?? Department::create(['title' => 'ZZ Dep', 'slug' => 'zz', 'status' => 1]); DB::table('users')->where('id', $nobody->id)->update(['department_id' => $dep->id]);
    $paper = Supply::create(['name' => 'ZZ Paper', 'unit' => 'ream', 'last_cost' => 2500, 'status' => true]); $st = app(SupplyStore::class); $st->opening($paper, $labA, 50, 'none');
    $base = collect($r->supplies($from, $to, $boss)[0]['rows'])->firstWhere(0, $dep->title)[2] ?? 0;
    $st->give($labA->id, ['department', $dep->id], [['item' => $paper->id, 'quantity' => 10]], null, null); $st->give($labA->id, ['staff', $nobody->id], [['item' => $paper->id, 'quantity' => 4]], null, null);
    $st->bringBack(Movement::where('supply_item_id', $paper->id)->where('to_type', 'department')->first(), 3, null);
    [$by, $used] = $r->supplies($from, $to, $boss); $z = collect($used['rows'])->first(fn ($x) => $x[0] === $dep->title && $x[1] === 'ZZ Paper');
    check('a department: its own, its staff, less what came back', $z && $z[2] === 11.0 && $z[4] === 27500, json_encode($z)); check('and the cost in the totals', collect($by['rows'])->firstWhere(0, $dep->title)[2] - $base === 27500);
    foreach (['property', 'events', 'supplies'] as $w) {
        [$code, $body] = $http($boss, 'GET', "/admin/equipment/reports?what=$w"); check("page $w", $code === 200 && str_contains($body, 'eq-table'), $code);
        [$code, $body] = $http($boss, 'GET', "/admin/equipment/reports?what=$w&file=0"); check("Excel $w", $code === 200 && str_starts_with($body, 'PK'), $code);
    }
    [$code, $body] = $http($viewer, 'GET', '/admin/equipment/reports?what=supplies'); check('no supplies without that right', $code === 200 && !str_contains($body, 'Supplies used'));
    [, , $err] = $http($boss, 'GET', '/admin/equipment/reports?what=events&from=2027-02-01&to=2027-01-01'); check('dates the wrong way round are refused', $err !== '');

    echo "\nMenu, home and guide\n";
    [$code, $body] = $http($office, 'GET', '/admin/equipment'); check('the clearance office has a front page', $code === 200 && str_contains($body, 'Give a clearance') && str_contains($body, 'admin/equipment/clearance'));
    [$code, $body] = $http($owner, 'GET', '/admin/equipment'); check('the property manager too, with room checks', $code === 200 && str_contains($body, 'Check the rooms') && !str_contains($body, 'Give a clearance'));
    check('the guide follows the rights', array_keys(PropertyGuide::topicsFor($office->fresh())) === ['clearance'] && isset(PropertyGuide::topicsFor($owner)['room-check-approve']) && !isset(PropertyGuide::topicsFor($owner)['clearance']));
    foreach (["/admin/equipment/guide", '/admin/equipment/checks', '/admin/equipment/clearance', "/admin/admission/student/{$mary->id}"] as $u) { [$code, $body] = $http($boss, 'GET', $u); check("$u opens", $code === 200, $code); }
    } catch (Throwable $e) {
    $fail++; echo "  FAIL  stopped: " . get_class($e) . ' ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
