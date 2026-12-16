<?php

/*
|--------------------------------------------------------------------------
| The training copy (testbed)
|--------------------------------------------------------------------------
|
| TESTBED=true turns an install into the training copy: every page and every
| printed document says so, and nothing it does reaches the outside world --
| no email, no SMS, no payment, no report to EduTrustPay. Leave it unset on
| every real install; nothing in App\Testbed runs there.
|
| The data on a training copy is made from a real school's database by
| `php artisan testbed:anonymise`, which replaces every person in it. That
| command refuses to run unless TESTBED is true AND the database is named in
| `database` below, so it cannot touch a real one.
|
*/

return [
    'enabled' => (bool) env('TESTBED', false),

    // The only database testbed:anonymise may rewrite.
    'database' => env('TESTBED_DATABASE'),

    // Every made-up person's address ends in this. Nothing is ever sent.
    'email_domain' => env('TESTBED_EMAIL_DOMAIN', 'testbed.paxhi.org'),

    // Images the letter editor may keep. Everything else it holds becomes a
    // "SAMPLE" picture: letters carry real signatures and stamps.
    'safe_editor_images' => [
        // the PAXHI crest
        'editor_1786091619_xzqJYcLF28.png', 'editor_1789529174_5Iof6IrzJM.png', 'editor_1789529246_LRI4OJNvK2.jpg',
        'editor_1792750569_oX6bBnL9zj.png', 'editor_1792750658_IWWiolA0fw.png',
        // ruled lines
        'editor_1789529384_FfqXgovx4p.png', 'editor_1792751317_EgAPaqdcHM.png', 'editor_1792751398_lS6rvIoUiK.png',
    ],

    // Easy-to-remember logins, one per job. Each goes to somebody who already
    // holds that role in the copied data, so their screens have work in them.
    'logins' => [
        'superadmin' => 'Super Admin',
        'administrator' => 'Administrator',
        'bursar' => 'Accountant',
        'registry' => 'Registery',
        'records' => 'Records Officer',
        'academic' => 'Academic Affairs',
        'studentaffairs' => 'Student Affairs',
        'hr' => 'Human Resource',
        'hod' => 'HOD',
        'lecturer' => 'Lecturer',
        'vc' => 'VC',
    ],
];
