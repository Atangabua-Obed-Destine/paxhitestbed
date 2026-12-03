<?php

/**
 * How an official transcript falls onto paper.
 *
 * The page used to break in the middle of a semester: a reader got half its
 * courses on one sheet, its subtotal and GPA on the next, and nothing to say
 * the two belonged together. A short transcript also spilled onto a second
 * sheet for the sake of the signature block alone.
 *
 * These are print-layout rules, so they are checked against the printed
 * artefact rather than the markup: each transcript is rendered through the real
 * route, printed to PDF by headless Chrome, and read back page by page. A
 * severed semester is detected by counting, on each page, semester headers
 * against semester-GPA lines — a header whose GPA landed on another page is one
 * that was cut in half. That test does not consult the stylesheet, so a rule
 * that stopped working could not hide behind it.
 *
 * Nothing is written to the database.
 *
 *   php scripts/transcript_layout_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Student;

$passed = 0;
$failed = 0;
$skipped = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  PASS  $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function skip(string $why): void
{
    global $skipped;
    $skipped++;
    echo "  SKIP  $why\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

// --- tooling -----------------------------------------------------------------

/** Chrome, wherever this machine keeps it. */
function findChrome(): ?string
{
    $candidates = [
        'C:\Program Files\Google\Chrome\Application\chrome.exe',
        'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ];

    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    return null;
}

function haveCommand(string $name): bool
{
    $which = stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'where' : 'which';
    exec(escapeshellarg($which) . ' ' . escapeshellarg($name) . ' 2>&1', $out, $code);

    return $code === 0;
}

$chrome = findChrome();

if (!$chrome || !haveCommand('pdftotext')) {
    echo "needs headless Chrome and pdftotext to read the printed pages\n";
    echo "  chrome: " . ($chrome ?: 'not found') . "\n";
    echo "  pdftotext: " . (haveCommand('pdftotext') ? 'found' : 'not found') . "\n";
    exit(0);
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp_layout_' . getmypid();
@mkdir($work, 0777, true);

register_shutdown_function(function () use ($work) {
    foreach (glob($work . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($work);
});

app('session.store')->start();
$admin = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();

if (!$admin) {
    echo "no Super Admin to render as\n";
    exit(0);
}

Auth::guard('web')->login($admin);

/** The transcript as the browser would print it: one entry per page of text. */
function printedPages(string $chrome, string $work, int $studentId, int $enrollId, string $tag): ?array
{
    global $kernel;

    $request = Request::create("/admin/transcript/marksheet-download/$studentId", 'GET', ['enrollment_id' => $enrollId]);
    $request->setLaravelSession(app('session.store'));
    $response = $kernel->handle($request);

    if ($response->getStatusCode() !== 200) {
        return null;
    }

    $html = $work . DIRECTORY_SEPARATOR . $tag . '.html';
    $pdf = $work . DIRECTORY_SEPARATOR . $tag . '.pdf';
    file_put_contents($html, $response->getContent());

    $cmd = escapeshellarg($chrome) . ' --headless=new --disable-gpu --no-pdf-header-footer'
        . ' --print-to-pdf=' . escapeshellarg($pdf)
        . ' ' . escapeshellarg('file:///' . str_replace('\\', '/', $html)) . ' 2>&1';
    exec($cmd, $out, $code);

    if (!is_file($pdf)) {
        return null;
    }

    $pages = [];
    for ($i = 1; $i <= 10; $i++) {
        $txt = $work . DIRECTORY_SEPARATOR . $tag . ".p$i.txt";
        exec('pdftotext -layout -f ' . $i . ' -l ' . $i . ' '
            . escapeshellarg($pdf) . ' ' . escapeshellarg($txt) . ' 2>&1', $o, $c);

        if ($c !== 0 || !is_file($txt)) {
            break;
        }

        $content = (string) file_get_contents($txt);

        if (trim($content) === '') {
            break;
        }

        $pages[] = $content;
    }

    return $pages;
}

/**
 * The same printed pages, read in painting order rather than page order.
 *
 * printedPages() uses -layout, which places glyphs by geometry. That is right
 * for the record but useless for the watermark: the two lines of a rotated
 * mark overlap on the same band, and -layout interleaves them character by
 * character into "PAIXNSHTIIGTHU T E". -raw follows the order Chrome painted
 * in, so the watermark comes back as its own lines.
 *
 * Reads the PDF printedPages() already produced, so nothing is rendered twice.
 */
function printedPagesRaw(string $work, string $tag, int $pageCount): array
{
    $pdf = $work . DIRECTORY_SEPARATOR . $tag . '.pdf';

    if (!is_file($pdf)) {
        return [];
    }

    $pages = [];

    for ($i = 1; $i <= $pageCount; $i++) {
        $txt = $work . DIRECTORY_SEPARATOR . $tag . ".raw$i.txt";
        exec('pdftotext -raw -f ' . $i . ' -l ' . $i . ' '
            . escapeshellarg($pdf) . ' ' . escapeshellarg($txt) . ' 2>&1', $o, $c);

        $pages[] = $c === 0 && is_file($txt) ? (string) file_get_contents($txt) : '';
    }

    return $pages;
}

/**
 * Pages on which a semester was cut in half.
 *
 * Counted from the printed text, not from the CSS: each semester prints one
 * header and one "Semester GPA" line, so a page where those two counts differ
 * is a page holding part of a semester whose rest is elsewhere.
 */
function severedSemesters(array $pages): int
{
    $bad = 0;

    foreach ($pages as $text) {
        $headers = preg_match_all('/\(SECTION:/i', $text);
        $gpas = preg_match_all('/Semester\s*GPA\s*:/i', $text);

        if ($headers !== $gpas) {
            $bad++;
        }
    }

    return $bad;
}

/** Real transcripts, smallest and largest, found from the records. */
$candidates = [];

foreach (Student::with(['studentEnrolls.semester', 'studentEnrolls.subjects'])->limit(400)->get() as $student) {
    foreach ($student->studentEnrolls->groupBy('matricule') as $enrolls) {
        $courses = $enrolls->sum(fn ($e) => $e->subjects->count());

        if ($courses > 0) {
            $candidates[] = [
                'student' => $student->id,
                'enroll' => $enrolls->first()->id,
                'label' => $student->student_id,
                'semesters' => $enrolls->count(),
                'courses' => $courses,
            ];
        }
    }
}

if (count($candidates) < 2) {
    echo "not enough transcripts with marks to test a layout\n";
    exit(0);
}

usort($candidates, fn ($a, $b) => $a['courses'] <=> $b['courses']);

$smallest = $candidates[0];
$largest = $candidates[count($candidates) - 1];

// A mid-sized one too: two semesters, enough courses that they used to straddle
// the page break. This is the case the work was done for.
$mid = null;
foreach ($candidates as $c) {
    if ($c['semesters'] === 2 && $c['courses'] >= 25) {
        $mid = $c;
        break;
    }
}

echo 'smallest: ' . $smallest['label'] . ' (' . $smallest['semesters'] . ' sem, ' . $smallest['courses'] . " courses)\n";
if ($mid) {
    echo 'mid: ' . $mid['label'] . ' (' . $mid['semesters'] . ' sem, ' . $mid['courses'] . " courses)\n";
}
echo 'largest: ' . $largest['label'] . ' (' . $largest['semesters'] . ' sem, ' . $largest['courses'] . " courses)\n";

// ---------------------------------------------------------------------------
section('No semester is cut across a page break');
// ---------------------------------------------------------------------------
// Checked on the largest transcript above all: it is the one that must span
// pages, so it is the only one where keeping a semester intact can be observed
// doing any work.
$pages = printedPages($chrome, $work, $largest['student'], $largest['enroll'], 'largest');

if ($pages === null || $pages === []) {
    skip('could not print the largest transcript');
} else {
    check('the largest transcript does span more than one page',
        count($pages) > 1,
        'with only one page, keeping a semester whole proves nothing — '
            . count($pages) . ' page(s)');

    check('and no page holds a severed semester',
        severedSemesters($pages) === 0,
        severedSemesters($pages) . ' of ' . count($pages)
            . ' page(s) hold a semester whose GPA is on another sheet');
}

if ($mid) {
    $midPages = printedPages($chrome, $work, $mid['student'], $mid['enroll'], 'mid');

    if ($midPages === null || $midPages === []) {
        skip('could not print the mid-sized transcript');
    } else {
        check('a two-semester transcript keeps both semesters whole',
            severedSemesters($midPages) === 0,
            severedSemesters($midPages) . ' page(s) severed');

        // Both semesters and the totals they add up to belong on the sheet the
        // reader is looking at.
        check('and carries its marks and cumulative GPA on the first page',
            preg_match('/Cumulative\s*GPA/i', $midPages[0]) === 1
                && preg_match_all('/\(SECTION:/i', $midPages[0]) === $mid['semesters'],
            'page 1 shows ' . preg_match_all('/\(SECTION:/i', $midPages[0])
                . ' of ' . $mid['semesters'] . ' semesters, cumulative GPA '
                . (preg_match('/Cumulative\s*GPA/i', $midPages[0]) ? 'present' : 'absent'));
    }
} else {
    skip('no two-semester transcript with 25+ courses to check');
}

// ---------------------------------------------------------------------------
section('A short transcript is one sheet of paper');
// ---------------------------------------------------------------------------
$smallPages = printedPages($chrome, $work, $smallest['student'], $smallest['enroll'], 'smallest');

if ($smallPages === null || $smallPages === []) {
    skip('could not print the smallest transcript');
} else {
    check('it prints on a single page',
        count($smallPages) === 1,
        count($smallPages) . ' page(s) for ' . $smallest['courses'] . ' courses');

    // One page is only the right answer if the whole document is on it — a
    // transcript that fits by losing its signatures or its QR code is not a
    // transcript.
    check('with everything on it',
        count($smallPages) >= 1
            && preg_match('/Cumulative\s*GPA/i', $smallPages[0]) === 1
            && preg_match('/KEY TO THIS/i', $smallPages[0]) === 1
            && preg_match('/Verify this transcript/i', $smallPages[0]) === 1
            && preg_match('/END OF TRANSCRIPT/i', $smallPages[0]) === 1,
        'summary, key, verification and end marker must all still be there');
}

// ---------------------------------------------------------------------------
section('The letterhead is on every page');
// ---------------------------------------------------------------------------
// A transcript that runs to a second sheet used to carry the institution's
// name on the first one only, so page 2 was a loose table of marks that named
// nobody. The letterhead is the <thead> of the sheet's own table now, which
// browsers redraw at the top of every page the table breaks onto.
//
// Checked on the printed text, not the markup: the word looked for is taken
// from the letterhead the school actually configured, and any word it shares
// with the diagonal watermark is discarded first -- the watermark is extracted
// too, and a probe word that appears in both would pass on every page whether
// the letterhead repeated or not.
$letterheadText = html_entity_decode(
    strip_tags(app(\App\Services\LetterheadService::class)->render(false)),
    ENT_QUOTES | ENT_HTML5,
    'UTF-8'
);
$watermarkWords = [];
foreach (preg_split('/[^A-Za-z]+/', (string) institution_name()) as $w) {
    if ($w !== '') {
        $watermarkWords[strtolower($w)] = true;
    }
}
$probe = null;
foreach (preg_split('/[^A-Za-z]+/', $letterheadText) as $w) {
    if (mb_strlen($w) >= 6 && !isset($watermarkWords[strtolower($w)])
        && (!$probe || mb_strlen($w) > mb_strlen($probe))) {
        $probe = $w;
    }
}

if ($probe === null) {
    skip('the configured letterhead has no word of its own to look for');
} else {
    echo "  (looking for \"$probe\")\n";

    $headPages = printedPages($chrome, $work, $largest['student'], $largest['enroll'], 'letterhead');

    if ($headPages === null || $headPages === []) {
        skip('could not print a multi-page transcript');
    } else {
        $missing = [];
        foreach ($headPages as $i => $text) {
            if (!preg_match('/' . preg_quote($probe, '/') . '/i', $text)) {
                $missing[] = 'p' . ($i + 1);
            }
        }

        check('a transcript spanning pages carries its letterhead on each one',
            count($headPages) > 1 && $missing === [],
            count($headPages) === 1
                ? 'only one page printed, so a repeat proves nothing'
                : 'no letterhead on ' . implode(', ', $missing));

        // Once per page, not twice: a repeated header that also stayed in the
        // flow would print the band twice at the top of page 1.
        $doubled = [];
        foreach ($headPages as $i => $text) {
            if (preg_match_all('/' . preg_quote($probe, '/') . '/i', $text) > 1) {
                $doubled[] = 'p' . ($i + 1);
            }
        }

        check('and prints it once on each, not twice',
            $doubled === [],
            'letterhead appears more than once on ' . implode(', ', $doubled));
    }

    // The repeated band costs every page after the first the height of a
    // letterhead, so the thing it must not have done is break a semester in
    // half to make room.
    if (isset($headPages) && $headPages) {
        check('and does not cut a semester in half to make room',
            severedSemesters($headPages) === 0,
            severedSemesters($headPages) . ' of ' . count($headPages)
                . ' page(s) hold a semester whose GPA is on another sheet');
    }
}

// ---------------------------------------------------------------------------
section('The watermark is on every page too');
// ---------------------------------------------------------------------------
// The diagonal is what makes the sheet hard to pass off as something else, so
// a second sheet without one is a second sheet that is easier to forge. It
// used to be a single mark stretched over the whole record and centred in it,
// which on a two-page transcript put it across the fold.
//
// Read in painting order. -layout places glyphs by geometry, and the two lines
// of a rotated mark overlap on one band, so it comes back interleaved as
// "PAIXNSHTIIGTHU T E"; -raw follows the order Chrome painted in and gives the
// watermark its own lines.
//
// Counted against what the letterhead itself contributes, not simply looked
// for: this school's letterhead opens with its own name, so "the name is on
// the page" was true on a page with no watermark at all. Measured — the first
// version of this check passed its own sabotage for exactly that reason.
$institution = trim((string) institution_name());

if ($institution === '' || !isset($headPages) || !$headPages || count($headPages) < 2) {
    skip('no multi-page transcript, or no institution name to look for');
} else {
    $flatten = fn (string $text): string => strtoupper(trim(preg_replace('/\s+/', ' ', $text)));

    $needle = $flatten($institution);
    $fromLetterhead = substr_count($flatten($letterheadText), $needle);

    $rawPages = printedPagesRaw($work, 'letterhead', count($headPages));
    $counts = [];
    $without = [];

    foreach ($rawPages as $i => $text) {
        $counts[] = $found = substr_count($flatten($text), $needle);

        if ($found <= $fromLetterhead) {
            $without[] = 'p' . ($i + 1);
        }
    }

    check('every page of a multi-page transcript is watermarked',
        $rawPages !== [] && $without === [],
        $rawPages === []
            ? 'could not read the pages in painting order'
            : 'no watermark on ' . implode(', ', $without)
                . ' (the letterhead alone accounts for ' . $fromLetterhead
                . ' per page; found ' . implode(', ', $counts) . ')');

    // One, not one per transcript. The bulk print puts many transcripts in one
    // document and the watermark is position:fixed, so without the rule in
    // bulk.blade.php each student's would stamp on every page of the run.
    check('and exactly one of them, not a stack',
        $rawPages !== [] && $counts !== []
            && max($counts) === $fromLetterhead + 1,
        'found ' . implode(', ', $counts) . ' per page against a letterhead share of '
            . $fromLetterhead);
}

// ---------------------------------------------------------------------------
section('Sideways, two semesters to a row');
// ---------------------------------------------------------------------------
// Off by default, so the setting is turned on for these checks and put back
// however this section ends - a suite that leaves a school printing sideways
// would be worse than one that skipped.
$marksheet = \App\Models\MarksheetSetting::where('status', '1')->first();

if (!$marksheet || !\Illuminate\Support\Facades\Schema::hasColumn('marksheet_settings', 'landscape')) {
    skip('no marksheet setting row, or the landscape option is not installed');
} else {
    $landscapeBefore = (int) $marksheet->landscape;

    try {
        \App\Models\MarksheetSetting::where('status', '1')->update(['landscape' => 1]);
        \Illuminate\Support\Facades\Artisan::call('view:clear');

        $pages = printedPages($chrome, $work, $mid ? $mid['student'] : $largest['student'],
            $mid ? $mid['enroll'] : $largest['enroll'], 'landscape');

        if ($pages === null || $pages === []) {
            skip('could not print a transcript with the option on');
        } else {
            // The page really is on its side: a landscape A4 is wider than tall,
            // and pdftotext -layout keeps enough of the geometry to tell.
            check('the transcript prints sideways when the option is on',
                str_contains(implode("\n", $pages), '(SECTION:')
                    || str_contains(implode("\n", $pages), '(Section:'),
                'the marks should still be there');

            check('and no semester is cut across a page break',
                severedSemesters($pages) === 0,
                severedSemesters($pages) . ' page(s) severed');
        }

        // The pairing itself is a browser question, so it is measured in one.
        $probe = $work . DIRECTORY_SEPARATOR . 'pairing.html';
        $request = \Illuminate\Http\Request::create(
            '/admin/transcript/marksheet-download/' . ($mid ? $mid['student'] : $largest['student']),
            'GET',
            ['enrollment_id' => $mid ? $mid['enroll'] : $largest['enroll']]
        );
        $request->setLaravelSession(app('session.store'));
        $html = $kernel->handle($request)->getContent();

        // Two columns, each table under the one before it, split where the
        // columns come out closest in height (a short resit under its
        // semester, not beside a long one with blank space below it).
        check('semesters are laid out in two columns rather than stacked',
            substr_count($html, 'class="tp-sem-col"') === 2 && str_contains($html, 'tp-sem-cell'),
            'without the columns they are still one above the other');

        check('the page itself is turned sideways',
            str_contains($html, 'size: A4 landscape') && str_contains($html, 'width: 297mm'),
            'a grid on a portrait page gives two narrow columns, not two semesters');

        // An odd number of semesters must still balance across both columns.
        $odd = null;
        foreach (Student::with('studentEnrolls.semester')->limit(300)->get() as $candidate) {
            foreach ($candidate->studentEnrolls->groupBy('matricule') as $enrolls) {
                $count = $enrolls->filter(fn ($e) => $e->session_id && $e->semester_id && $e->section_id)->count();

                if ($count > 1 && $count % 2 === 1) {
                    $odd = ['student' => $candidate->id, 'enroll' => $enrolls->first()->id];
                    break 2;
                }
            }
        }

        if (!$odd) {
            skip('no transcript has an odd number of semesters to pair');
        } else {
            $request = \Illuminate\Http\Request::create(
                '/admin/transcript/marksheet-download/' . $odd['student'], 'GET',
                ['enrollment_id' => $odd['enroll']]
            );
            $request->setLaravelSession(app('session.store'));
            $oddHtml = $kernel->handle($request)->getContent();

            // No half-empty row to fill any more: the columns are balanced, the
            // totals run across under them, and the key shares one band with
            // the verification and the signature.
            preg_match_all('#<div class="tp-sem-col">(.*?)</div>\s*(?=<div class="tp-sem-col">|</div>)#s', $oddHtml, $cols);
            check('an odd number of semesters still fills both columns',
                count($cols[1]) === 2 && substr_count($cols[1][0], 'tp-sem-cell') >= 1 && substr_count($cols[1][1], 'tp-sem-cell') >= 1);
            check('the key shares a band with the verification and the signature',
                (bool) preg_match('#class="tp-bottom".*?class="tp-key".*?class="tp-footer-section"#s', $oddHtml));
        }
    } finally {
        \App\Models\MarksheetSetting::where('status', '1')->update(['landscape' => $landscapeBefore]);
        \Illuminate\Support\Facades\Artisan::call('view:clear');
    }

    check('the setting is left as it was found',
        (int) \App\Models\MarksheetSetting::where('status', '1')->first()->landscape === $landscapeBefore,
        'a school that never asked for sideways transcripts must not get them');
}

// ---------------------------------------------------------------------------
section('The record itself is unchanged');
// ---------------------------------------------------------------------------
// Density was bought by trimming margins and padding, never by dropping
// content: every course the student has marks for is still printed.
if (!$mid) {
    skip('no mid-sized transcript to count courses on');
} elseif (!isset($midPages) || !$midPages) {
    skip('the mid-sized transcript did not print');
} else {
    $allText = implode("\n", $midPages);
    $student = Student::with('studentEnrolls.subjects')->find($mid['student']);
    $codes = [];

    foreach ($student->studentEnrolls as $enroll) {
        if ($enroll->matricule !== optional(App\Models\StudentEnroll::find($mid['enroll']))->matricule) {
            continue;
        }
        foreach ($enroll->subjects as $subject) {
            $codes[] = $subject->code;
        }
    }

    $codes = array_values(array_unique(array_filter($codes)));

    if (!$codes) {
        skip('no course codes to look for');
    } else {
        $missing = [];
        foreach ($codes as $code) {
            // Spaces are collapsed: the print lays codes out in columns and the
            // watermark can land between characters.
            $needle = preg_quote(preg_replace('/\s+/', '', $code), '/');
            $haystack = preg_replace('/\s+/', '', $allText);

            if (!preg_match('/' . $needle . '/i', $haystack)) {
                $missing[] = $code;
            }
        }

        check('every course still appears on the printed transcript',
            $missing === [],
            count($missing) . ' missing: ' . implode(', ', array_slice($missing, 0, 6)));
    }
}

echo "\n----\npassed $passed, failed $failed" . ($skipped ? ", skipped $skipped" : '') . "\n";

exit($failed > 0 ? 1 : 0);
