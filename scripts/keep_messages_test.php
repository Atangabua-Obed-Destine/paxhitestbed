<?php

/*
 * A message waiting for the next page survives the background requests.
 * Nothing is saved. Run: php scripts/keep_messages_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Middleware\KeepMessages;
use Illuminate\Http\Request;

$ok = $bad = 0;
$check = function (string $what, bool $yes) use (&$ok, &$bad) { $yes ? $ok++ : $bad++; echo $yes ? '  ok    ' : '  FAILED ', $what, "\n"; };

$store = new Illuminate\Session\Store('t', new Illuminate\Session\ArraySessionHandler(10));
$visit = function (string $method, array $headers = []) use ($store) {
    $store->start();
    $request = Request::create('/admin/x', $method);
    $request->headers->add($headers);
    $request->setLaravelSession($store);
    $seen = null;
    (new KeepMessages)->handle($request, function () use ($store, &$seen) { $seen = $store->get('refused'); return response('ok'); });
    $store->save();

    return $seen;
};
$say = function () use ($store) { $store->start(); $store->flash('refused', 'Not deleted.'); $store->save(); };
$ajax = ['X-Requested-With' => 'XMLHttpRequest'];

$say();
$check('the next page shows the message', $visit('GET') === 'Not deleted.');
$check('and only once', $visit('GET') === null);

$say();
$visit('GET', $ajax);
$visit('GET', ['Accept' => 'application/json']);
$check('two background requests do not use it up', $visit('GET') === 'Not deleted.');
$check('and it is still shown only once', $visit('GET') === null);

$visit('GET', $ajax);
$check('a background request brings nothing back', $visit('GET') === null);

$groups = app(App\Http\Kernel::class)->getMiddlewareGroups()['web'];
$check('it runs right after the session starts', array_search(KeepMessages::class, $groups) === array_search(Illuminate\Session\Middleware\StartSession::class, $groups) + 1);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
