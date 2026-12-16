<?php

namespace App\Support;

/**
 * The icon the staff and student apps install with.
 *
 * public/pwa holds the default set (the PAXHI crest). A site with a crest of
 * its own keeps a set in a folder beside it and names the folder in its .env:
 * PWA_ICONS=sahik reads public/pwa/sahik. Without that, every school's app
 * would carry PAXHI's crest, because the code is the same everywhere.
 *
 * Made with: php artisan pwa:icons --source=crest.png --set=sahik
 */
class AppIcons
{
    /** Where an icon is, and when it changed: a phone keeps an icon until its address changes. */
    public static function url(int $size): ?string
    {
        return self::file('icon-' . $size . '.png');
    }

    /** @return array<int, array<string, string>> the manifest's list */
    public static function manifest(): array
    {
        $icons = [];
        foreach ([192, 512] as $size) {
            if ($src = self::url($size)) {
                $icons[] = ['src' => $src, 'sizes' => $size . 'x' . $size, 'type' => 'image/png', 'purpose' => 'any'];
            }
        }
        // Android masks icons into a circle; without a maskable one it crops the crest's edges off.
        if ($src = self::file('icon-maskable-512.png')) {
            $icons[] = ['src' => $src, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        return $icons;
    }

    /** The folder of this site's set, as a public path: 'pwa' or 'pwa/sahik'. */
    public static function folder(): string
    {
        $set = (string) config('pwa.icons');

        return preg_match('/^[a-z0-9_-]+$/', $set) && is_dir(public_path('pwa/' . $set)) ? 'pwa/' . $set : 'pwa';
    }

    private static function file(string $name): ?string
    {
        foreach (array_unique([self::folder(), 'pwa']) as $folder) {
            $path = public_path($folder . '/' . $name);
            if (is_file($path)) {
                return asset($folder . '/' . $name) . '?v=' . filemtime($path);
            }
        }

        return null;
    }
}
