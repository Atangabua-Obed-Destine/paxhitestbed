<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The season's greeting
    |--------------------------------------------------------------------------
    |
    | The school wishes everyone a merry Christmas and a happy new year on the
    | website, the sign-in pages and the two portals. It shows from the first
    | of these days to the last, both included, by the school's own clock, and
    | then stops by itself. FESTIVE=false in .env stops it at once.
    |
    | Next season: move the days and the year.
    |
    */

    'enabled' => env('FESTIVE', true),

    'from' => '2026-12-01',

    'until' => '2027-01-20',

    // The year being welcomed.
    'year' => 2027,

];
