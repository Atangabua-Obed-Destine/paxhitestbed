<?php

namespace App\Support;

/**
 * Pictures inside letters that the public must not be able to download: the
 * registrar's signature and the school's stamp.
 *
 * They are kept in storage, not under public/, but keep the address the editor
 * wrote into the letter (uploads/editor/editor_123_abc.png). With no such file
 * under public/, the web server hands that address to the application, and
 * Admin\PrivatePictureController shows it only to staff who may see the letter.
 * A PDF reads the file itself (App\Services\DocumentHtml).
 */
class PrivatePictures
{
    public const ADDRESS = 'uploads/editor';

    public static function folder(): string
    {
        return storage_path('app/private/editor');
    }

    /** The file behind an address such as uploads/editor/editor_123_abc.png, or null. */
    public static function find(string $address): ?string
    {
        if (!preg_match('#^' . self::ADDRESS . '/([A-Za-z0-9_-]+\.(?:png|jpe?g|gif|webp|bmp))$#i', $address, $m)) {
            return null;
        }
        $path = self::folder() . DIRECTORY_SEPARATOR . $m[1];

        return is_file($path) ? $path : null;
    }
}
