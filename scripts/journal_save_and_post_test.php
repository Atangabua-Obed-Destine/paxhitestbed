<?php
/**
 * "Save and post" on a new journal entry: saved as a draft, then opened with the
 * posting review on screen; posted only once the review is confirmed. Rolled back.
 */
chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$n = $fail = 0;
function check(string $label, $ok, string $d = ''): void { global $n, $fail; $n++; $fail += $ok ? 0 : 1; echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($d !== '' ? "   [$d]" : '') . "\n"; }

$session = app('session.store'); $session->start();
$call = function (string $m, string $uri, array $p = []) use ($kernel, $session) {
    if ($m !== 'GET') { $p['_token'] = $session->token(); }
    $r = Request::create($uri, $m, $p); $r->setLaravelSession($session);
    return $kernel->handle($r);
};

DB::beginTransaction();
try {
    $year = FiscalYear::where('is_closed', false)->where('start_date', '<=', today())->where('end_date', '>=', today())->first();
    $acc = fn ($code) => ChartOfAccount::where('account_code', $code)->where('account_category', 'detail')->value('id');
    $entry = fn (string $d, array $extra = []) => ['entry_date' => today()->toDateString(), 'fiscal_year_id' => $year->id, 'journal_type' => 'general', 'description' => $d,
        'lines' => [['account_id' => $acc('571'), 'debit' => 1500, 'credit' => 0], ['account_id' => $acc('758'), 'debit' => 0, 'credit' => 1500]]] + $extra;

    $admin = User::role('Super Admin')->where('status', '1')->first();
    Auth::guard('web')->login($admin);

    $form = (string) $call('GET', '/admin/journal-entries/create')->getContent();
    check('someone who may post sees "Save and post"', (bool) preg_match('/<button[^>]*id="save-post-btn"[^>]*name="then" value="review">/', $form));

    $res = $call('POST', '/admin/journal-entries', $entry('JSP one', ['then' => 'review']));
    $je = JournalEntry::where('description', 'JSP one')->first();
    check('"Save and post" saves the entry', (bool) $je);
    check('it is not posted yet', $je && !$je->is_posted);
    check('it opens the entry with the review asked for', $res->isRedirect() && str_ends_with($res->headers->get('Location'), "/journal-entries/{$je->id}?review=post"), (string) $res->headers->get('Location'));
    $page = (string) $call('GET', "/admin/journal-entries/{$je->id}?review=post")->getContent();
    check('the page says it is a draft and opens the review', str_contains($page, 'id="post-review-note"') && str_contains($page, 'id="post-entry-form"') && str_contains($page, 'requestSubmit'));
    $review = (string) $call('POST', '/admin/review/dry-run', ['_review_target' => url("/admin/journal-entries/{$je->id}/post"), '_review_method' => 'POST'])->getContent();
    check('the review shows the lines that go into the books', str_contains($review, 'data-ok="1"') && str_contains($review, '571 ') && str_contains($review, '758 ') && str_contains($review, 'Balanced') && !str_contains($review, 'posts nothing'), substr(trim(preg_replace('/\s+/', ' ', strip_tags($review))), 0, 200));
    check('and posts nothing while reviewing', !$je->fresh()->is_posted);
    $call('POST', "/admin/journal-entries/{$je->id}/post");
    check('posting without the review is refused', !$je->fresh()->is_posted);
    $call('POST', "/admin/journal-entries/{$je->id}/post", ['reviewed' => 1]);
    check('confirmed in the review, it is posted', $je->fresh()->is_posted);
    $review = (string) $call('POST', '/admin/review/dry-run', ['_review_target' => url("/admin/journal-entries/{$je->id}/unpost"), '_review_method' => 'POST'])->getContent();
    check('un-posting shows the entry that leaves the books', str_contains($review, 'taken out of the books') && str_contains($review, '571 ') && $je->fresh()->is_posted, substr(trim(preg_replace('/\s+/', ' ', strip_tags($review))), 0, 300));
    check('the posted entry asks for nothing more', !str_contains((string) $call('GET', "/admin/journal-entries/{$je->id}?review=post")->getContent(), 'id="post-review-note"'));

    $call('POST', '/admin/journal-entries', $entry('JSP old field', ['post_immediately' => 1]));
    check('the old "post_immediately" field no longer posts', JournalEntry::where('description', 'JSP old field')->where('is_posted', 0)->exists());

    $clerk = User::where('status', '1')->get()->first(fn ($u) => $u->can('journal-entry-create') && !$u->can('journal-entry-post'));
    if ($clerk) {
        Auth::guard('web')->login($clerk);
        check('someone who may not post does not see "Save and post"', !str_contains((string) $call('GET', '/admin/journal-entries/create')->getContent(), 'name="then" value="review"'));
        $res = $call('POST', '/admin/journal-entries', $entry('JSP clerk', ['then' => 'review']));
        $c = JournalEntry::where('description', 'JSP clerk')->first();
        check('sending it anyway saves a plain draft', $c && !$c->is_posted && !str_contains((string) $res->headers->get('Location'), 'review=post'));
    } else {
        echo "  (no user who may create but not post: role check skipped)\n";
    }
} catch (\Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
}
echo "\n" . ($n - $fail) . " of $n passed\n";
exit($fail ? 1 : 0);
