<?php

/*
 * The public website: every page opens, its links lead somewhere, the search
 * finds, and each page wears the school's own colours. It only reads.
 *
 *     php scripts/front_site_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Front;
use Illuminate\Http\Request;

$passed = $failed = 0;
function check(string $what, bool $true, string $more = ''): void
{
    global $passed, $failed;
    $true ? $passed++ : $failed++;
    echo ($true ? '  ok   ' : '  FAIL ') . $what . (!$true && $more !== '' ? "  [$more]" : '') . PHP_EOL;
}
$get = function (string $path, array $headers = []) use ($kernel) {
    $request = Request::create($path, 'GET', [], [], [], $headers);
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), (string) $response->getContent()];
};

$program = App\Models\Program::where('status', 1)->whereNotNull('slug')->first();
$faculty = App\Models\Faculty::where('status', 1)->whereNotNull('slug')->first();
$news = App\Models\Web\News::where('status', 1)->first();
$event = App\Models\Web\WebEvent::where('status', 1)->first();
$project = App\Models\Project::where('is_active', 1)->first();
$page = App\Models\Web\Page::where('status', 1)->first();

echo "Every page opens\n";
$pages = array_filter(['/', '/programs', '/faculties', '/admissions', '/about', '/campus-life', '/news', '/event', '/gallery', '/faq', '/projects', '/downloads',
    $program ? '/programs/' . $program->slug : null, $faculty ? '/faculties/' . $faculty->slug : null, $news ? "/news/{$news->id}/{$news->slug}" : null,
    $event ? "/event/{$event->id}/{$event->slug}" : null, $project ? '/projects/' . $project->id : null, $page ? '/page/' . $page->slug : null]);
$html = [];
foreach ($pages as $path) {
    [$code, $body] = $get($path);
    $html[$path] = $body;
    check("$path", $code === 200 && str_contains($body, 'fw fw--' . Front::palette()) && substr_count($body, '<h1') >= 1, "status $code, headings " . substr_count($body, '<h1'));
}

echo "What is on them\n";
$home = $html['/'];
check('the description is the page\'s own', (bool) preg_match('/<meta name="description" content="[^"]{40,}"/', $home) && $home !== $html['/programs']);
preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $home, $m);
$about = json_decode($m[1] ?? '', true);
check('the school\'s card for search engines reads, with its own address', ($about['name'] ?? '') === institution_name() && ($about['address']['streetAddress'] ?? null) == optional(Front::contact())->address);
$count = Front::faculties()->sum(fn ($f) => $f->programs->count());
check("the front page counts the $count programmes", !$count || str_contains($home, 'data-count="' . $count . '"'));
check('no page shows code instead of words', !preg_grep('/&lt;\/?(p|div|span|br)\b/', array_intersect_key($html, array_flip(['/', '/about', '/faculties', '/programs']))));

echo "Links on the front page, the menu and the footer\n";
preg_match_all('/href="([^"#]+)"/', $home, $links);
$ours = collect($links[1])->map(fn ($l) => html_entity_decode($l))->filter(fn ($l) => str_starts_with($l, url('/')))->map(fn ($l) => substr($l, strlen(url('/'))) ?: '/')
    ->reject(fn ($l) => preg_match('#\.(css|js|png|jpe?g|webp|woff2|ico|webmanifest)(\?|$)#i', $l) || str_contains($l, 'lang=') || str_contains($l, '/download/'))->unique()->values();
$bad = $ours->filter(function ($l) use ($get, $html) {
    return !isset($html[$l]) && !in_array($get($l)[0], [200, 302], true);
});
check($ours->count() . ' links lead somewhere', $bad->isEmpty(), $bad->implode(', '));
$files = App\Models\Web\Resource::where('status', 1)->get()->filter(fn ($r) => !is_file(public_path('uploads/resources/' . $r->file_path)));
check('the documents are there to download', $files->isEmpty(), $files->pluck('title')->implode(', '));

echo "Search\n";
if ($program) {
    $word = collect(explode(' ', Front::programme($program)['name']))->sortByDesc(fn ($w) => mb_strlen($w))->first();
    $found = json_decode($get('/api/search?q=' . urlencode($word))[1], true);
    check("the header's search finds \"$word\"", collect($found)->contains(fn ($r) => str_ends_with($r['url'], '/programs/' . $program->slug)));
    check('the programmes page finds it too', str_contains($get('/programs?q=' . urlencode($word))[1], '/programs/' . $program->slug));
}
check('one letter finds nothing', $get('/api/search?q=a')[1] === '[]');
check('% is a letter like another, not everything', $get('/api/search?q=' . urlencode('%%'))[1] === '[]');
check('a list instead of a word does no harm', $get('/api/search?q[]=a')[0] === 200 && $get('/programs?q[]=a')[0] === 200);
check('something that does not exist says so', str_contains($get('/programs?q=zzqqxx')[1], 'fw-none'));

echo "Names\n";
check('capitals become a title', Front::tidy('SCHOOL OF ENGINEERING AND DESIGN') === 'School of Engineering and Design');
check('what is not in capitals stays', Front::tidy('PAXHI Celebrates its day') === 'PAXHI Celebrates its day');
check('the level leaves the name', Front::programme('HND - SOFTWARE ENGINEERING') === ['name' => 'Software Engineering', 'level' => 'HND']);

echo PHP_EOL . "$passed passed, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
