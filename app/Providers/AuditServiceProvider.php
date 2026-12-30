<?php

namespace App\Providers;

use App\Models\Applicant;
use App\Services\Audit\Recorder;
use App\Services\Audit\WatchedConnection;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Connects the audit trail to everything that writes. See App\Services\Audit\Recorder. */
class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Recorder::class);

        if (config('audit.enabled', true)) {
            Connection::resolverFor('mysql', fn ($pdo, $database, $prefix, $config) => new WatchedConnection($pdo, $database, $prefix, $config));
        }
    }

    public function boot(): void
    {
        if (!config('audit.enabled', true)) {
            return;
        }

        // Every model, also one that is written tomorrow. The line itself is
        // made where the row is written (WatchedBuilder).
        foreach (['creating' => 'insert', 'updating' => 'update', 'deleting' => 'delete'] as $event => $op) {
            Event::listen("eloquent.{$event}: *", function (string $name, array $data) use ($op) {
                if (($data[0] ?? null) instanceof Model) {
                    app(Recorder::class)->modelWriting($op, $data[0]);
                }
            });
        }

        Event::listen(TransactionRolledBack::class, fn ($e) => app(Recorder::class)->rolledBack($e->connection->transactionLevel()));

        $this->signIns();
        $this->tasks();
    }

    /** Staff and students are written down by their own login pages; applicants were not at all. */
    private function signIns(): void
    {
        Event::listen(Login::class, function (Login $e) {
            if ($e->guard === 'applicant' && !(request()->hasSession() && request()->session()->has('impersonate_applicant_admin_id'))) {
                app(Recorder::class)->say('logged_in', $e->user, __('Applicant signed in'), null, null, $e->user);
            }
        });
        Event::listen(Logout::class, function (Logout $e) {
            if ($e->guard === 'applicant' && $e->user && !(request()->hasSession() && request()->session()->has('impersonate_applicant_admin_id'))) {
                app(Recorder::class)->say('logged_out', $e->user, __('Applicant signed out'), null, null, $e->user);
            }
        });
        Event::listen(Failed::class, function (Failed $e) {
            if ($e->guard === 'applicant') {
                app(Recorder::class)->say('failed_login', $e->user instanceof Applicant ? $e->user : new Applicant(), null, null, ['email' => $e->credentials['email'] ?? null]);
            }
        });
    }

    private function tasks(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            if ($e->command && !app(Recorder::class)->busy()) {
                app(Recorder::class)->beginTask($e->command);
            }
        });
        Event::listen(CommandFinished::class, function (CommandFinished $e) {
            $recorder = app(Recorder::class);
            if ($recorder->taskIs((string) $e->command)) {
                $recorder->afterwards($recorder->end($e->exitCode === 0 ? 'done' : 'failed'));
            }
        });

        // The worker runs for hours: each of its jobs is an action of its own.
        Event::listen(JobProcessing::class, function (JobProcessing $e) {
            if ($e->connectionName !== 'sync') {
                app(Recorder::class)->beginTask('job:' . class_basename($e->job->resolveName()));
            }
        });
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function ($e) {
            if ($e->connectionName !== 'sync') {
                $recorder = app(Recorder::class);
                $recorder->afterwards($recorder->end($e instanceof JobProcessed ? 'done' : 'failed'));
            }
        });
    }
}
