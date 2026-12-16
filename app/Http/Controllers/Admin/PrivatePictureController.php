<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\PrivatePictures;

/**
 * Shows a letter's signature or stamp in the letter editor. Anyone who may not
 * open the letters gets the same answer as for a picture that does not exist.
 */
class PrivatePictureController extends Controller
{
    public function show(string $file)
    {
        $path = PrivatePictures::find(PrivatePictures::ADDRESS . '/' . $file);
        $user = auth('web')->user();

        abort_unless($path && $user && $user->canAny([
            'degree-type-view', 'degree-type-create', 'degree-type-edit', 'degree-type-delete',
        ]), 404);

        return response()->file($path, ['Cache-Control' => 'private, no-store']);
    }
}
