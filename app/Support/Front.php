<?php

namespace App\Support;

use App\Models\Web\TopbarSetting;
use Illuminate\Support\Str;

/** Small things every page of the public website needs. */
class Front
{
    /** Schools whose colours are in public/front/front.css (.fw--pax, .fw--sahik). */
    private const PALETTES = ['pax', 'sahik'];

    /** The school's colours: a class on the page (config/front.php). */
    public static function palette(): string
    {
        $name = strtolower((string) config('front.palette'));

        return in_array($name, self::PALETTES, true) ? $name : 'pax';
    }

    /** The address of a file of the website's, new whenever the file changes. */
    public static function asset(string $file): string
    {
        $path = public_path('front/' . $file);

        return asset('front/' . $file) . (is_file($path) ? '?v=' . filemtime($path) : '');
    }

    /**
     * The crest, or null when there is no file. The logo the office uploaded is
     * made for a menu (64 points across) and blurs when it is larger, so the
     * same crest drawn large on nothing, public/front/crest-<palette>.png, comes first.
     */
    public static function crest(): ?string
    {
        $file = 'crest-' . self::palette() . '.png';

        return is_file(public_path('front/' . $file)) ? self::asset($file) : upload_or('setting', optional(\App\Models\Setting::first())->logo_path);
    }

    /**
     * A title as it reads in a sentence. The office types many of them in
     * capitals, which is right on a form and shouts on a page. Anything that is
     * not all capitals is left as it was typed.
     */
    public static function tidy(?string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title));

        if ($title === '' || mb_strtoupper($title) !== $title || mb_strtolower($title) === $title) {
            return $title;
        }

        $title = mb_convert_case($title, MB_CASE_TITLE, 'UTF-8');
        $title = preg_replace_callback('/(?<=[\s])(And|Of|In|The|For|With|To|At|On|A|An)(?=\s)/u', fn ($m) => mb_strtolower($m[1]), $title);

        // Short forms stay as they are written.
        return preg_replace_callback('/\b(Hnd|Bts|Hpd|Ict|It|Hiv|Uba|Mou|Pax|Paxhi|Sahik|Catuc|Vc|Dvc)\b/u', fn ($m) => mb_strtoupper($m[1]), $title);
    }

    /**
     * A programme as the website names it: "HND - SOFTWARE ENGINEERING" is
     * Software Engineering, and HND is its level.
     *
     * @return array{name: string, level: ?string}
     */
    public static function programme($programme): array
    {
        $title = is_object($programme) ? (string) $programme->title : (string) $programme;
        $level = null;

        if (preg_match('/^\s*(HND|HPD|BTS|B\.?\s?SC|B\.?\s?TECH|BA|MA|M\.?\s?SC|BACHELOR|DEGREE)\s*[-–—:]\s*(.+)$/iu', $title, $m)) {
            $level = strtoupper(str_replace(' ', '', $m[1]));
            $title = $m[2];
        }

        return ['name' => self::tidy($title), 'level' => $level];
    }

    /** Phone, email, address and hours. */
    public static function contact(): ?TopbarSetting
    {
        static $row = false;

        return $row === false ? $row = TopbarSetting::first() : $row;
    }

    /** The first words of a long text, cut at the end of a sentence where there is one. */
    public static function opening(?string $html, int $limit): string
    {
        $text = excerpt($html, 100000);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit);
        $end = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '! '), (int) mb_strrpos($cut, '? '));

        return $end > $limit * .45 ? mb_substr($cut, 0, $end + 1) : excerpt($html, $limit);
    }

    /** The words of a heading that land one after the other. */
    public static function words(string $text): \Illuminate\Support\HtmlString
    {
        $out = '';
        foreach (preg_split('/\s+/u', trim($text)) as $i => $word) {
            $out .= ($i ? ' ' : '') . '<span style="--w:' . $i . '">' . e($word) . '</span>';
        }

        return new \Illuminate\Support\HtmlString($out);
    }

    /**
     * Faculties that offer something, each with its programmes: the front page,
     * the menu and the footer all show them.
     */
    public static function faculties()
    {
        static $rows = null;

        return $rows ??= \App\Models\Faculty::where('status', 1)
            ->with(['programs' => fn ($q) => $q->where('status', 1)->orderBy('title')])
            ->orderBy('id')->get()
            ->filter(fn ($faculty) => $faculty->programs->isNotEmpty())->values();
    }

    /** Where someone who wants to apply goes: straight in while applications are open. */
    public static function applyUrl(): string
    {
        return \App\Models\ApplicationSetting::status() ? route('application.start') : url('/admissions');
    }
}
