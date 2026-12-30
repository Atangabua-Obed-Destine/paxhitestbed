<?php

/**
 * School statistics: every figure equals the list behind it, every table adds
 * up to the total, and only people who may see the lists see the figures.
 * Rolled back: php scripts/school_statistics_test.php
 * With "look": only reads what is there and opens the pages (live sites).
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Program;
use App\Models\Religion;
use App\Services\SchoolStatistics;
use App\Support\TypedNames;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$look = in_array('look', $argv, true);
config(['session.driver' => 'array', 'audit.enabled' => false]);
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed') && !preg_match('/^[\d.]+$|localhost/', $host)) {
    $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host);
}

$ok = 0; $bad = 0;
$check = function (string $what, $got, $want = true) use (&$ok, &$bad) {
    if ($got === $want) { $ok++; return; }
    $bad++; echo "FAIL  $what: got " . json_encode($got) . ', expected ' . json_encode($want) . "\n";
};
$open = function (User $user, string $path) use ($http, $host) {
    Auth::forgetGuards();
    Auth::guard('web')->setUser($user);

    return $http->handle(Request::create('https://' . $host . $path, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']));
};

// ---- Names as typed
foreach (['South West' => 'South West', 'Southwest' => 'South West', 'Southweat' => 'South West', 'Souhwest' => 'South West', 'North -West' => 'North West', 'NORTHWEST REGION' => 'North West',
    'NW' => 'North West', 'Nothwest' => 'North West', 'Bamenda' => 'North West', 'North-Ouest' => null, 'Nord-Ouest' => 'North West', 'Extrême-Nord' => 'Far North', 'west' => 'West', 'East' => 'East',
    'South' => 'South', 'North' => 'North', 'Presbyterian' => null, 'Cameroon' => null, '' => null, '0' => null, 'Région du Centre' => 'Centre'] as $typed => $want) {
    $check("region \"$typed\"", TypedNames::region((string) $typed), $want);
}
$check('region by number', TypedNames::region('1', [1 => 'NorthWest']), 'North West');
$list = [1 => 'Baptist', 3 => 'Catholic', 8 => 'Presbyterian', 6 => 'Muslim'];
foreach (['3' => 'Catholic', 'Catholic' => 'Catholic', 'catholic church' => 'Catholic', 'Roman Catholic' => 'Catholic', 'Presbytarian' => 'Presbyterian', 'Apostolic' => 'Apostolic', 'APOSTOLIC CHURCH' => 'Apostolic Church',
    'Glorious Church' => 'Glorious Church', 'Church of Christ' => 'Church of Christ', 'Islam' => 'Muslim', '' => null, '99' => null] as $typed => $want) {
    $check("religion \"$typed\"", TypedNames::religion((string) $typed, $list), $want);
}
$check('one church, two ways', [TypedNames::religionKey('Apostolic'), TypedNames::religionKey('Church of Christ')], [TypedNames::religionKey('APOSTOLIC  Church'), 'churchofchrist']);
$check('nationality', [TypedNames::nationality('Cameroonian'), TypedNames::nationality('CAMEROON'), TypedNames::nationality('nigerian'), TypedNames::nationality(' ')], ['Cameroonian', 'Cameroonian', 'Nigerian', null]);

DB::beginTransaction();

// ---- What is counted
if (!$look) {
    $year = DB::table('sessions')->where('current', 1)->value('id');
    $old = DB::table('sessions')->insertGetId(['title' => 'Stats 2001/2002', 'start_date' => '2001-09-01', 'end_date' => '2002-07-31', 'current' => 0, 'status' => 1]);
    $programme = Program::whereNotNull('faculty_id')->first();
    $sem = fn ($y) => DB::table('semesters')->insertGetId(['title' => "Stats semester Y$y", 'year' => $y, 'status' => 1]);
    [$y1, $y2] = [$sem(1), $sem(2)];
    $section = DB::table('sections')->value('id');
    $catholic = Religion::where('title', 'Catholic')->value('id');
    $before = new SchoolStatistics();
    $was = SchoolStatistics::count($before->students());
    $wasNot = $before->notEnrolled()->count();
    $line = fn (SchoolStatistics $s, string $by, string $key) => $s->table($s->students(), $by)->firstWhere('key', $key)['total'] ?? 0;
    $wasLine = fn ($by, $key) => $line($before, $by, $key);

    $n = 0;
    $student = function (array $with, array $enrols) use (&$n, $programme, $section) {
        $n++;
        $like = (array) DB::table('students')->first();
        unset($like['id']);
        $id = DB::table('students')->insertGetId(array_merge($like, ['student_id' => "STATS$n", 'registration_no' => null, 'email' => "stats$n@test.local", 'first_name' => "Stats$n", 'last_name' => 'Tester',
            'program_id' => $programme->id, 'gender' => 1, 'dob' => now()->subYears(19)->toDateString(), 'religion' => null, 'present_province' => null, 'permanent_province' => null, 'nationality' => null, 'status' => 1], $with));
        foreach ($enrols as [$session, $semester, $status]) {
            DB::table('student_enrolls')->insert(['student_id' => $id, 'program_id' => $programme->id, 'session_id' => $session, 'semester_id' => $semester, 'section_id' => $section, 'status' => $status]);
        }

        return $id;
    };

    $student(['gender' => 2, 'present_province' => 'Southweat', 'religion' => 'Catholic'], [[$year, $y1, 2], [$year, $y2, 1]]); // counted once, in year 2
    $student(['gender' => 2, 'present_province' => 'South West', 'religion' => (string) $catholic], [[$year, $y1, 1], [$old, $y1, 2]]);
    $student(['gender' => 1, 'dob' => now()->subMonths(5)->toDateString(), 'present_province' => 'Presbyterian'], [[$year, $y1, 1]]); // born this year
    $student(['gender' => 3], [[$year, $y1, 0], [$year, $y1, 1]]);
    $student(['gender' => 1], [[$year, $y1, 0]]);                        // switched off: not enrolled
    $student(['gender' => 1], [[$old, $y2, 1]]);                         // last enrolled long ago
    $student(['gender' => 1, 'status' => 0], [[$year, $y1, 1], [$old, $y1, 2]]); // left the school

    $s = new SchoolStatistics();
    $now = SchoolStatistics::count($s->students());
    $check('students added this year (male, female, other, all)', [$now['m'] - $was['m'], $now['f'] - $was['f'], $now['u'] - $was['u'], $now['total'] - $was['total']], [1, 2, 1, 4]);
    $check('not enrolled', $s->notEnrolled()->count() - $wasNot, 2);
    $check('year 2 once', $line($s, 'level', '2') - $wasLine('level', '2'), 1);
    $check('year 1', $line($s, 'level', '1') - $wasLine('level', '1'), 3);
    $check('two spellings of South West', $line($s, 'region', 'south-west') - $wasLine('region', 'south-west'), 2);
    $check('unclear region', $line($s, 'region', 'unclear') - $wasLine('region', 'unclear'), 1);
    $check('Catholic by number and by word', $line($s, 'religion', 'catholic') - $wasLine('religion', 'catholic'), 2);
    $check('impossible date of birth', $line($s, 'age', 'none') - $wasLine('age', 'none'), 1);
    $check('18 to 20', $line($s, 'age', 'b') - $wasLine('age', 'b'), 3);

    $past = new SchoolStatistics(['year' => (string) $old]);
    $check('an old year keeps those who left since', SchoolStatistics::count($past->students())['total'], 3);
    $check('ages at the end of that year', $past->on->toDateString(), '2002-07-31');
    $check('nobody is "not enrolled" in an old year', $past->notEnrolled()->count(), 0);
    $check('all years', $past->overTheYears()->firstWhere('key', $old)['total'], 3);
}

// ---- Every figure equals its list, every table its total
foreach ([[], ['level' => '1'], ['in' => 'f' . Program::whereNotNull('faculty_id')->value('faculty_id')], ['year' => (string) DB::table('sessions')->orderBy('start_date')->value('id')], ['year' => 'x', 'in' => ['a'], 'level' => '-1']] as $ask) {
    $s = new SchoolStatistics($ask);
    $name = json_encode($ask);
    foreach (['students' => $s->studentTables(), 'staff' => $s->staffTables()] as $of => $tables) {
        $total = SchoolStatistics::count($of === 'staff' ? $s->staff() : $s->students());
        foreach ($tables as $by => $table) {
            foreach (['m', 'f', 'u', 'total'] as $c) {
                $check("$name $of $by adds up ($c)", $table['rows']->sum($c), $total[$c]);
            }
            $wrong = 0;
            foreach ($table['rows'] as $r) {
                foreach ([null => 'total', '1' => 'm', '2' => 'f', '0' => 'u'] as $sex => $c) {
                    $wrong += $s->behind($of, $by, $r['key'], (string) $sex)['rows']->count() !== $r[$c];
                }
            }
            $check("$name $of $by figures equal their lists", $wrong, 0);
        }
    }
    $check("$name this year in all years", $s->overTheYears()->firstWhere('key', $s->year?->id)['total'] ?? 0, $s->students()->count());
}
$plain = DB::table('student_enrolls as e')->join('students as t', 't.id', '=', 'e.student_id')->where('t.status', '1')->whereIn('e.status', [1, 2])->where('e.session_id', DB::table('sessions')->where('current', 1)->value('id'))->distinct()->count('e.student_id');
$check('students this year, counted another way', (new SchoolStatistics())->students()->count(), $plain);
$check('staff, counted another way', (new SchoolStatistics())->staff()->count(), User::where('status', '1')->count());

// ---- Who may open what
$base = '/admin/report/statistics';
$tried = [];
foreach (User::where('status', '1')->get() as $u) {
    $see = [$u->can('student-view'), $u->can('user-view')];
    if (isset($tried[json_encode($see)])) { continue; }
    $tried[json_encode($see)] = 1;
    $who = $u->getRoleNames()->implode('/') . ' ' . json_encode($see);
    $any = $see[0] || $see[1] ? 200 : 403;
    foreach (['', '/print', '/excel'] as $page) {
        $r = $open($u, $base . $page);
        $check("$who $page", $r->getStatusCode(), $any);
        if ($page === '' && $any === 200) {
            $check("$who sees students", str_contains($r->getContent(), 'id="stYear"'), $see[0]);
            $check("$who sees staff", str_contains($r->getContent(), 'of=staff'), $see[1]);
            $check("$who has it in the menu", str_contains($r->getContent(), '>School statistics</a>'));
        }
    }
    foreach (['students' => $see[0], 'staff' => $see[1]] as $of => $may) {
        $check("$who list of $of", $open($u, "$base/people?of=$of&sex=2")->getStatusCode(), $may ? 200 : 403);
        $check("$who list of $of as Excel", $open($u, "$base/people?of=$of&excel=1")->getStatusCode(), $may ? 200 : 403);
    }
}
$admin = User::role('Super Admin')->where('status', '1')->first();
$check('an unknown table is refused', $open($admin, "$base/people?of=students&by=password&is=1")->getStatusCode(), 404);
$check('odd addresses do not break it', $open($admin, "$base?year[]=1&in[]=2&level=abc")->getStatusCode(), 200);
$check('odd list addresses do not break it', $open($admin, "$base/people?of[]=1&by[]=2&sex=9&is=%3Cb%3E")->getStatusCode(), 200);
foreach (array_keys(SchoolStatistics::CHECKS) as $k) {
    $check("list to put right: $k", $open($admin, "$base/people?of=students&by=check&is=$k")->getStatusCode(), 200);
}
$t = microtime(true);
$open($admin, $base);
echo 'page in ' . round(microtime(true) - $t, 2) . " s\n";

DB::rollBack();
echo "$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
