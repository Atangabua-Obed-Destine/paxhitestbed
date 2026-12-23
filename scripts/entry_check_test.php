<?php
/**
 * The accounts follow a corrected date, and the income and expense forms
 * point out a wrong year and money recorded already. Everything is rolled back.
 *
 *   php scripts/entry_check_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

use App\Models\{Expense, FiscalYear, Income, JournalEntry};
use App\Services\Accounting\{EntryCheck, LedgerHealth};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

config(['session.driver' => 'array']);
$app->instance('middleware.disable', false);
$pass = 0; $fail = 0;
$check = function ($label, $ok, $detail = '') use (&$pass, &$fail) {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $detail === '' ? '' : "   [$detail]") . "\n";
};
$user = App\User::role('Super Admin')->where('status', 1)->first();
$host = getenv('STAFF_HOST') ?: (parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost');

DB::beginTransaction();
try {
    Auth::guard('web')->setUser($user);
    $fy = FiscalYear::getActiveFiscalYear();
    $before = FiscalYear::whereDate('end_date', '<', $fy->start_date)->orderByDesc('end_date')->first();
    $right = Carbon::parse($fy->start_date)->addDays(40)->min(now())->toDateString();
    $typo = $before ? Carbon::parse($before->end_date)->subDays(20)->toDateString() : Carbon::parse($right)->subDays(9)->toDateString();
    $live = fn ($kind, $id) => JournalEntry::where('reference_type', $kind)->where('reference_id', $id)->where('is_reversed', 0)->get();

    echo "A corrected date\n";
    foreach (['expense' => Expense::class, 'income' => Income::class] as $kind => $model) {
        $category = DB::table('journal_entries as j')->join($kind . 's as s', 's.id', '=', 'j.reference_id')->where('j.reference_type', $kind)->value('s.category_id');
        $row = new $model;
        $row->forceFill(['category_id' => $category, 'title' => 'ZZ Transport for the panel', 'amount' => 123457, 'date' => $typo, 'payment_method' => 2, 'status' => 1, 'created_by' => $user->id])->save();
        $first = $live($kind, $row->id);
        $check("$kind: recorded on the date typed", $first->count() === 1 && Carbon::parse($first[0]->entry_date)->toDateString() === $typo, $first->count());

        $row = $model::find($row->id);
        $row->date = $right;
        $row->save();
        $now = $live($kind, $row->id);
        $check("$kind: the accounts move with the correction, to the right day and year",
            $now->count() === 1 && Carbon::parse($now[0]->entry_date)->toDateString() === $right && (int) $now[0]->fiscal_year_id === $fy->id,
            json_encode($now->map->only(['entry_date', 'fiscal_year_id'])));
    }
    $drift = collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'date_drift');
    $check('no entry in the books is dated differently from its transaction', (int) $drift['count'] === 0, (string) $drift['count']);

    echo "What is pointed out\n";
    $look = app(EntryCheck::class);
    $e = Expense::where('title', 'ZZ Transport for the panel')->first();
    $r = $look->look('expense', '2005-11-22', 5, 'x', null);
    $check('a year before the books', str_contains((string) $r['date'], '22/11/2005'), json_encode($r));
    if ($before) {
        $r = $look->look('expense', $typo, 5, 'x', null);
        $check('a date in last year', str_contains((string) $r['date'], $before->name), json_encode($r));
    }
    $check('nothing for a date in the current year', $look->look('expense', $right, 5, 'x', null)['date'] === null);
    $far = Carbon::parse($right)->subDays(61)->toDateString();
    $r = $look->look('expense', $far, 123457, 'Transportation', null);
    $check('the same amount under a similar title, two months apart', count($r['similar']) === 1 && $r['similar'][0]['title'] === $e->title, json_encode($r));
    $check('not when only the amount agrees', $look->look('expense', $far, 123457, 'Generator repairs', null)['similar'] === []);
    $check('not across income and expenses', $look->look('expense', $far, 123456, 'Transportation', null)['similar'] === []);
    $r = $look->look('expense', Carbon::parse($e->date)->toDateString(), 123457, $e->title, (int) $e->category_id, $e->id);
    $check('nothing when a record is opened and left as it is', $r === ['date' => null, 'similar' => []], json_encode($r));

    echo "On the form\n";
    $get = function ($path) use ($kernel, $host, $user) { Auth::guard('web')->setUser($user); return $kernel->handle(Illuminate\Http\Request::create("https://$host$path")); };
    $res = $get('/admin/account/entry-check?kind=expense&date=2005-11-22&amount=123457&title=Transport');
    $json = json_decode((string) $res->getContent(), true);
    $check('the form gets its answer', $res->getStatusCode() === 200 && $json['date'] && count($json['similar']) === 1, $res->getStatusCode() . ' ' . substr((string) $res->getContent(), 0, 150));
    foreach (["/admin/account/expense/create" => 'expense', "/admin/account/income/create" => 'income', "/admin/account/expense/{$e->id}/edit" => 'expense'] as $path => $kind) {
        $res = $get($path);
        $check("$path asks it", $res->getStatusCode() === 200 && str_contains($res->getContent(), 'data-kind="' . $kind . '"') && str_contains($res->getContent(), 'entry-check'), (string) $res->getStatusCode());
    }
} catch (Throwable $x) {
    $check('ran to the end', false, $x->getMessage() . ' ' . basename($x->getFile()) . ':' . $x->getLine());
} finally {
    while (DB::transactionLevel() > 0) { DB::rollBack(); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
