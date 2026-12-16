<?php
/**
 * A letter's signature and stamp: in the PDF, in the editor for the staff who
 * write the letters, and nowhere else.
 *
 * Makes two small pictures of its own and removes them. Writes nothing to the
 * database.
 *
 * Run: php scripts/private_pictures_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Admin\EditorImageUploadController;
use App\Services\DocumentHtml;
use App\Support\PrivatePictures;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

$passed = $failed = 0;
function check(string $what, bool $ok, string $why = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $why ? "\n        " . $why : '') . "\n";
}

$made = [];
$upload = function (array $fields) use (&$made): string {
    $tmp = tempnam(sys_get_temp_dir(), 'sig');
    $im = imagecreatetruecolor(120, 60);
    imagefill($im, 0, 0, imagecolorallocate($im, 20, 40, 160));
    imagepng($im, $tmp);
    $file = new UploadedFile($tmp, 'signature.png', 'image/png', null, true);
    $request = Request::create('/admin/editor/upload-image', 'POST', $fields, [], ['file' => $file]);
    $location = json_decode((new EditorImageUploadController())->upload($request)->getContent(), true)['location'] ?? '';
    $made[] = $name = basename($location);

    return $name;
};
// Each request in a fresh guard, as a browser's would be.
$open = function (string $address, ?User $user) use ($kernel) {
    auth('web')->forgetUser();
    $user && auth('web')->setUser($user);

    return $kernel->handle(Request::create(url($address)));
};

try {
    $private = $upload(['private' => '1']);
    $public = $upload([]);
    $address = 'uploads/editor/' . $private;

    echo "\nWhere it is kept\n";
    check('a picture added to a letter is not under public/', $private !== '' && !is_file(public_path($address)) && is_file(PrivatePictures::folder() . '/' . $private));
    check('a picture added anywhere else still is', is_file(public_path('uploads/editor/' . $public)));

    echo "\nWho can open it\n";
    $may = User::where('status', 1)->get()->first(fn ($u) => $u->can('degree-type-edit'));
    $mayNot = User::where('status', 1)->get()->first(fn ($u) => !$u->canAny(['degree-type-view', 'degree-type-create', 'degree-type-edit', 'degree-type-delete']));
    check('the public: not found', $open($address, null)->getStatusCode() === 404);
    check('staff who do not handle the letters: not found', $mayNot && $open($address, $mayNot)->getStatusCode() === 404);
    $shown = $open($address, $may);
    check('staff who write the letters: shown', $may && $shown->getStatusCode() === 200 && str_starts_with((string) $shown->headers->get('Content-Type'), 'image/png'), (string) $shown->getStatusCode());
    check('and not kept by the browser', str_contains((string) $shown->headers->get('Cache-Control'), 'no-store'));
    foreach (['uploads/editor/nothing_here.png', 'uploads/editor/..%2F..%2F.env', 'uploads/editor/%2e%2e%2fx.png'] as $bad) {
        check('nothing else comes out: ' . $bad, $open($bad, $may)->getStatusCode() === 404);
    }

    echo "\nIn the letter\n";
    $stored = '<p>Yours</p><img src="../../../../' . $address . '" width="120" height="60">';
    $pdfHtml = (string) DocumentHtml::prepare($stored, true);
    check('the PDF is given the file itself', str_contains($pdfHtml, $private) && str_contains($pdfHtml, 'private'), $pdfHtml);
    $with = strlen(Barryvdh\DomPDF\Facade\Pdf::loadHTML($pdfHtml)->output());
    $without = strlen(Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Yours</p>')->output());
    check('and prints it', $with > $without + 200, "$with bytes with, $without without");
    check('on screen it keeps its address', str_contains((string) DocumentHtml::prepare($stored), $address));
    check('the letter editor asks for private', str_contains(file_get_contents(resource_path('views/admin/degree-type/form-config.blade.php')), 'paxEditorPrivatePictures = true'));
} finally {
    foreach (array_filter($made) as $name) {
        @unlink(PrivatePictures::folder() . '/' . $name);
        @unlink(public_path('uploads/editor/' . $name));
    }
}

echo "\npassed $passed, failed $failed\n";
exit($failed ? 1 : 0);
