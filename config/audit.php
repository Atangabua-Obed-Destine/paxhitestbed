<?php

return [

    // Off only to get a site working again if recording itself ever broke it.
    'enabled' => env('AUDIT_ENABLED', true),

    // Also record writes that never go through a model: bulk updates and
    // deletes, links between records, and rows MySQL removes by itself along
    // with the record they belong to.
    'watch_tables' => env('AUDIT_WATCH_TABLES', true),

    // One statement that touches more rows than this is kept as one line that
    // says how many, instead of a line for each.
    'row_limit' => 200,
];
