<?php
/**
 * The loading screen, and one click meaning one action.
 *
 * A screen that says a click landed is easy; the work is knowing when not to
 * show it. A new tab, a stored file or a print popup leaves the page exactly
 * where it is, so a screen shown on those clicks would never go away — worse
 * than showing nothing at all. Most of this suite is that list. A file made by
 * the application is different: its coming closes the screen.
 *
 * Behaviour like this only exists in a browser, so the cases are driven in
 * headless Chrome against the real partial, as the layouts include it.
 *
 * Nothing here writes.
 *
 * Usage: php scripts/loading_screen_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label" . ($detail !== '' ? "\n          $detail" : '') . "\n";
    }
}

$chrome = 'C:\Program Files\Google\Chrome\Application\chrome.exe';

if (!is_file($chrome)) {
    echo "Chrome is not installed here, and these checks need a browser.\n";
    exit(1);
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'loading_screen_test';
@mkdir($work, 0777, true);

// ---------------------------------------------------------------------------

echo "\n== The screen reaches the pages ==\n";

$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$admin = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first()
    ?: App\User::where('is_admin', 1)->where('status', '1')->first();
Auth::guard('web')->login($admin);

$render = function (string $url) use ($kernel) {
    $request = Request::create($url, 'GET');
    $request->setLaravelSession(app('session.store'));
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), (string) $response->getContent()];
};

[$status, $dashboard] = $render('/admin/dashboard');

check('an admin page carries it', $status === 200 && str_contains($dashboard, 'id="app-loading"'), "status $status");
check('with the school\'s badge', str_contains($dashboard, 'alt="" width="34"') && str_contains($dashboard, (string) App\Support\AppIcons::url(192)));
check('and it starts out of the way', !str_contains($dashboard, 'app-loading is-visible'));
check('once', substr_count($dashboard, 'id="app-loading"') === 1);

foreach (['admin/layouts/master', 'student/layouts/master', 'auth/layouts/master', 'auth/layouts/staff-master', 'auth/layouts/student-master', 'auth/2fa-verify',
    'web/student/2fa-verify', 'application/portal/layout', 'application/apply', 'errors/403', 'errors/404'] as $layout) {
    $source = file_get_contents(__DIR__ . "/../resources/views/{$layout}.blade.php");
    check("first thing on the page: {$layout}", preg_match("/<body[^>]*>\\s*@include\\('partials\\.loading-screen'\\)/", $source) === 1);
}
Auth::guard('web')->logout();
foreach (['/admin/login', '/student/login', '/application/login'] as $url) {
    [$status, $html] = $render($url);
    check("the sign-in page {$url} has it", $status === 200 && substr_count($html, 'id="app-loading"') === 1, "status $status");
}

// ---------------------------------------------------------------------------

echo "\n== What a click does, in a browser ==\n";

// The real partial, in a page holding one of every case it has to judge.
$screen = view('partials.loading-screen')->render();
$page = <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8"><title>cases</title></head><body>
{$screen}
<a id="normal" href="/admin/fees-student-report">ordinary</a>
<a id="newtab" href="/admin/dashboard" target="_blank">new tab</a>
<a id="download" href="/admin/transcript/marksheet-download/45?enrollment_id=132">download</a>
<a id="exportlink" href="/admin/application/report/export">export</a>
<a id="hash" href="#">nothing</a>
<a id="modal" href="#pay" data-bs-toggle="modal">dialog</a>
<a id="optout" class="js-no-loading" href="/admin/dashboard">opted out</a>
<form id="goodform" action="/admin/dashboard" method="get"><input name="q" value="x"><button type="submit" id="goodsubmit">Send</button></form>
<form id="badform" action="/admin/dashboard" method="get"><input name="needed" required><button type="submit" id="badsubmit">Send</button></form>
<a id="saved" href="/uploads/content/notes.docx">a stored file</a>
<a id="picture" href="/admin/dashboard"><i>i</i></a>
<form id="upform" action="/admin/dashboard" method="post"><input type="file" id="upfile" name="f"><button type="submit" id="upsubmit">Send</button></form>
<form id="saveform" action="/admin/dashboard" method="post"><button type="submit" id="savesubmit">Save</button></form>
<a id="refused" href="/admin/dashboard">called off</a>
<script>
// Nothing here really leaves: the move is stopped, but the page's own handlers
// have not refused the click, which is what the screen goes by.
window.__submits = 0;
navigation.addEventListener('navigate', function (e) { if (e.cancelable) { e.preventDefault(); } });
document.addEventListener('submit', function (e) { if (!e.defaultPrevented) { window.__submits++; } });
document.getElementById('refused').addEventListener('click', function (e) { e.preventDefault(); });
window.visible = function () { return document.getElementById('app-loading').classList.contains('is-visible'); };
var wait = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };
window.runCases = async function () {
    var out = {};
    async function clickCase(name, id, init) {
        window.appLoading.hide();
        document.getElementById(id).dispatchEvent(new MouseEvent('click', Object.assign({bubbles: true, cancelable: true}, init || {})));
        await wait(20);
        out[name] = window.visible();
    }
    await clickCase('ordinary', 'normal'); out['says'] = document.querySelector('.app-loading__word').textContent;
    await clickCase('newtab', 'newtab');
    await clickCase('download', 'download'); out['downloadSays'] = document.querySelector('.app-loading__panel').textContent.replace(/\\s+/g, ' ').trim();
    out['ringed'] = document.getElementById('download').getAttribute('data-going') !== null;
    await clickCase('saved', 'saved');
    await clickCase('export', 'exportlink');
    await clickCase('hash', 'hash');
    await clickCase('modal', 'modal');
    await clickCase('optout', 'optout');
    await clickCase('ctrl', 'normal', {ctrlKey: true});
    await clickCase('middle', 'normal', {button: 1});
    await clickCase('refused', 'refused');
    window.appLoading.hide(); window.__moves = 0;
    navigation.addEventListener('navigate', function () { window.__moves++; });
    for (var n = 0; n < 3; n++) { document.getElementById('normal').click(); await wait(30); }
    out['threeClicks'] = window.__moves;
    window.appLoading.hide();
    out['unringed'] = document.querySelectorAll('[data-going]:not(#newtab):not(#saved)').length === 0;
    var give = new DataTransfer(); give.items.add(new File(['x'], 'a.txt')); document.getElementById('upfile').files = give.files;
    document.getElementById('upsubmit').click(); await wait(20);
    out['uploadSays'] = document.querySelector('.app-loading__panel').textContent.replace(/\\s+/g, ' ').trim();
    window.appLoading.hide(); window.__submits = 0;
    document.getElementById('goodsubmit').click();
    document.getElementById('goodsubmit').click();
    await wait(20);
    out['validShows'] = window.visible();
    out['buttonLocked'] = document.getElementById('goodsubmit').disabled;
    document.getElementById('goodform').requestSubmit();
    document.getElementById('goodform').submit();
    out['submitsAfterTwoClicks'] = window.__submits;
    window.appLoading.hide();
    window.__submits = 0;
    document.getElementById('badsubmit').click();
    await wait(20);
    out['invalidShows'] = window.visible();
    out['invalidButtonUsable'] = !document.getElementById('badsubmit').disabled;
    out['invalidSubmits'] = window.__submits;
    document.getElementById('goodform').submit();
    out['scriptedShows'] = window.visible() && document.getElementById('goodsubmit').disabled;
    window.appLoading.hide();
    window.appLoading.show();
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    out['escapeCloses'] = !window.visible();
    window.appLoading.show();
    window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}));
    out['backLeavesHidden'] = !window.visible();
    window.appLoading.show('form');
    document.getElementById('goodform').setAttribute('data-sending', '1');
    var slow = document.querySelector('.app-loading__slow');
    out['quietAtFirst'] = slow.hidden;
    await wait(17000);
    out['stillThere'] = window.visible() && document.getElementById('goodform').hasAttribute('data-sending');
    out['saysSlow'] = slow.hidden ? '' : document.querySelector('.app-loading__panel').innerText.replace(/\\s+/g, ' ').trim();
    document.querySelector('.app-loading__stop').click();
    out['stopCloses'] = !window.visible();
    out['hidingFreesTheForm'] = !document.getElementById('goodform').hasAttribute('data-sending');
    out['stopWarns'] = document.getElementById('app-loading-note').textContent;
    window.appLoading.show('page', {href: '/admin/dashboard'}); await wait(4000);
    out['pageSoon'] = document.querySelector('.app-loading__panel').innerText.replace(/\\s+/g, ' ').trim();
    await wait(9000);
    out['pageLong'] = document.querySelector('.app-loading__panel').innerText.replace(/\\s+/g, ' ').trim();
    return out;
};
window.addEventListener('load', function () {
    setTimeout(async function () {
        var out; try { out = await window.runCases(); } catch (e) { out = {error: String(e)}; }
        document.body.setAttribute('data-probe', JSON.stringify(out));
    }, 400);
});
</script></body></html>
HTML;

$casesFile = $work . DIRECTORY_SEPARATOR . 'cases.html';
file_put_contents($casesFile, $page);

$command = '"' . $chrome . '" --headless=new --disable-gpu --virtual-time-budget=60000 --dump-dom "file:///'
    . str_replace('\\', '/', $casesFile) . '" 2>NUL';
$dom = shell_exec($command);

if (!preg_match('/data-probe="([^"]*)"/', (string) $dom, $match)) {
    echo "  FAIL  the browser did not report back — the page may have errored\n";
    echo "\n$passed passed, " . ($failed + 1) . " failed\n";
    exit(1);
}

$out = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

check('an ordinary link shows it', $out['ordinary'] === true);
check('a link that opens a new tab does not', $out['newtab'] === false);
check('what was pressed is marked, until it is over', $out['ringed'] === true && $out['unringed'] === true);
check('a link pressed three times goes once', $out['threeClicks'] === 1, (string) $out['threeClicks']);
check('sending files says so', str_contains($out['uploadSays'], 'Sending your files'), $out['uploadSays']);
check('a file made by the application shows it, and says so', $out['download'] === true && str_contains($out['downloadSays'], 'Preparing your file'), $out['downloadSays']);
check('and an export', $out['export'] === true);
check('a stored file does not: nothing would say it has come', $out['saved'] === false);
check('nor a link that goes nowhere (href="#")', $out['hash'] === false);
check('nor a dialog trigger', $out['modal'] === false);
check('nor anything opted out with js-no-loading', $out['optout'] === false);
check('nor a Ctrl-click, which opens a tab', $out['ctrl'] === false);
check('nor a middle-click', $out['middle'] === false);
check('nor a click the page itself calls off', $out['refused'] === false);

echo "\n== One click, one action ==\n";

check('submitting a valid form shows it', $out['validShows'] === true);
check('and locks the button that was pressed', $out['buttonLocked'] === true);
check('so two quick clicks send one submission, not two', $out['submitsAfterTwoClicks'] === 1,
    'sent ' . $out['submitsAfterTwoClicks']);

check('a form a script sends is covered too', $out['scriptedShows'] === true);

echo "\n== On a slow line ==\n";

check('it says nothing of slowness at first', $out['quietAtFirst'] === true);
check('after 17 seconds it is still there, and the form still locked', $out['stillThere'] === true);
check('and it says so, and offers to stop', str_contains($out['saysSlow'], 'Please do not send it again') && str_contains($out['saysSlow'], 'Stop waiting') && !str_contains($out['saysSlow'], 'Try again'), $out['saysSlow']);
check('stopping closes it', $out['stopCloses'] === true);
check('and warns that it may have been saved', str_contains($out['stopWarns'], 'may already have been saved'), $out['stopWarns']);

echo "\n== It never traps anybody ==\n";

check('a form the browser refuses shows nothing', $out['invalidShows'] === false);
check('and leaves its button usable, so it can be corrected', $out['invalidButtonUsable'] === true);
check('and sends nothing', $out['invalidSubmits'] === 0);
check('Esc closes it', $out['escapeCloses'] === true);
check('coming back with Back leaves it closed', $out['backLeavesHidden'] === true);
check('and closing it frees the form to be sent again', $out['hidingFreesTheForm'] === true);

echo "\n== What it says ==\n";

check('at once', $out['says'] === 'One moment', $out['says']);
check('soon', str_contains($out['pageSoon'], 'Nearly there') && !str_contains($out['pageSoon'], 'Stop waiting'), $out['pageSoon']);
check('and when it takes long', str_contains($out['pageLong'], 'This takes long') && str_contains($out['pageLong'], 'Try again') && str_contains($out['pageLong'], 'Stop waiting'), $out['pageLong']);

echo "\n$passed passed, $failed failed\n";

exit($failed > 0 ? 1 : 0);
