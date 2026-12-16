<?php

namespace App\Testbed;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Makes an install the training copy (config/testbed.php). Does nothing at
 * all unless TESTBED is true.
 *
 * The blocks here are the polite ones: they let a screen carry on as if the
 * message had gone. The server adds the hard one, a firewall rule that stops
 * this copy's user reaching anything outside the machine.
 */
class TestbedServiceProvider extends ServiceProvider
{
    public function register()
    {
        if (!config('testbed.enabled')) {
            return;
        }

        // Every PDF is marked, whichever screen makes it.
        $this->app->extend('dompdf.wrapper', function ($pdf, $app) {
            return new MarkedPdf($app['dompdf'], $app['config'], $app['files'], $app['view']);
        });
    }

    public function boot()
    {
        if (!config('testbed.enabled')) {
            return;
        }

        $this->app->make(Kernel::class)->pushMiddleware(MarkPages::class);

        // A training room shares one internet address, and the limit counts by address.
        config(['security.ddos.max_requests_per_minute' => 20000]);

        // Returning false drops the message, whatever mail settings a trainee
        // has typed in. The screen still reports it as sent.
        Event::listen(MessageSending::class, function (MessageSending $event) {
            Log::info('Testbed: email not sent', ['subject' => $event->message->getSubject()]);

            return false;
        });

        // Payment gateways, EduTrustPay and the assistant all call out through
        // here; each already copes with a service that is down.
        Http::fake(fn () => Http::response(['message' => 'Not available on the testbed'], 503));
    }
}
