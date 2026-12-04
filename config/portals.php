<?php

/*
|--------------------------------------------------------------------------
| The two portals on their own addresses
|--------------------------------------------------------------------------
|
| With these set, the student portal lives at its own host (for example
| student.paxhi.org) and the staff portal at another (staff.paxhi.org). A
| browser treats each host as a separate site, so each can be installed as
| an app of its own, with its own name and icon, and a student and a member
| of staff on one phone keep separate logins.
|
| Pages under /student and /admin opened at any other address are sent to
| their portal's host (App\Http\Middleware\PortalHosts). Leave both empty,
| as on every install that has no such hosts, and nothing moves.
|
| Set them only once the hosts resolve to this server and have a
| certificate: a redirect to an address that does not answer takes the
| portal down.
|
*/

return [
    'student_host' => env('PORTAL_STUDENT_HOST'),
    'staff_host' => env('PORTAL_STAFF_HOST'),
];
