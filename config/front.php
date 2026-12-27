<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The public website's colours
    |--------------------------------------------------------------------------
    |
    | The code is the same for every school; its colours are not. They are taken
    | from the crest: 'pax' (blue, gold and green) or 'sahik' (navy, red and
    | gold), in public/front/front.css. A site that already names its own set of
    | app icons (PWA_ICONS=sahik) gets the colours of the same name.
    |
    */

    'palette' => env('FRONT_PALETTE', env('PWA_ICONS') ?: 'pax'),

];
