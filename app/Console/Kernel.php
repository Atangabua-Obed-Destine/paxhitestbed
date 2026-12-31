<?php

namespace App\Console;

use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Console\Scheduling\Schedule;
use App\Models\ScheduleSetting;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Schedule the fees reminder command
        $schedule_setting = ScheduleSetting::where('slug', 'fees-schedule')->first();

        if(isset($schedule_setting)){
            if($schedule_setting->time){
                $schedule->command('fees:reminder')
                     ->dailyAt($schedule_setting->time);
            }else{
                $schedule->command('fees:reminder')
                     ->dailyAt('00:01');
            }
        }

        $schedule->command('notice:send')
                ->dailyAt('01:01');

        $schedule->command('content:send')
                ->dailyAt('02:01');
        
        // End expired class sessions and mark incomplete attendances as absent
        // Runs at 11:59 PM every day
        $schedule->command('class-sessions:end-expired')
                ->dailyAt('23:59');

        /*
         * Payment plans: mark instalments overdue once their grace period has
         * lapsed, and remind students of what falls due in the next week.
         *
         * Late fees are deliberately not scheduled. Both of these only report
         * what is already true, so running them daily can surprise nobody;
         * charging a late fee takes money off a student, and stays a decision
         * someone makes by running `payment-plan:maintain --apply-late-fees`.
         */
        $schedule->command('payment-plan:maintain --update-status --send-reminders')
                ->dailyAt('03:15');

        /*
         * ---------------------------------------------------------------
         * EdutrustPay reporting
         * ---------------------------------------------------------------
         *
         * This institution PUSHES a signed monthly summary to its body's
         * console. Nothing reaches in here: outbound HTTPS only, no inbound
         * endpoint, no tunnel.
         *
         * Separate jobs on purpose:
         *
         *   report, daybook and budget-sheet
         *              look at every month and prepare the ones that changed
         *   flush      delivers whatever is waiting, often, because this site's
         *              connectivity comes and goes, and prepares again what could
         *              not be prepared in the night
         *   heartbeat  says "still here" on the days there is nothing to send,
         *              without which a quiet month and a dead server look
         *              identical from the console
         *
         * All are no-ops unless EDUTRUSTPAY_ENABLED is true, so leaving
         * them scheduled on an unconfigured install costs nothing.
         */
        // Daily, not monthly: each looks at every month already sent, and at
        // this school year and the last, and sends again what has changed since.
        // Unchanged months are skipped. --to-date adds the month in progress, so
        // the console shows this month's money up to last night, as still open.
        // What could not be prepared is tried again by the delivery, below.
        $schedule->command('edutrustpay:report --months=3 --to-date')
                ->dailyAt('03:00')
                ->withoutOverlapping();

        // Its own job, so a large daybook failing cannot hold the report back.
        $schedule->command('edutrustpay:daybook --months=3 --to-date')
                ->dailyAt('03:15')
                ->withoutOverlapping();

        $schedule->command('edutrustpay:budget-sheet --months=3 --to-date')
                ->dailyAt('03:30')
                ->withoutOverlapping();

        $schedule->command('edutrustpay:flush')
                ->hourly()
                ->withoutOverlapping();

        $schedule->command('edutrustpay:heartbeat')
                ->dailyAt('05:30');

        /*
         * Fapshi sends each payment notification exactly once and never
         * retries, whatever this server answers. A restart, a deploy or a few
         * seconds of downtime is enough to lose the only notice that a student
         * paid their platform fee — and that student would go on being asked
         * for money they had already handed over.
         *
         * So the webhook is the fast path and this is the one that guarantees
         * the outcome. Every five minutes, because a student waiting to get
         * into the portal is waiting in front of the screen.
         *
         * A no-op unless FAPSHI_ENABLED is true and credentials are set, so
         * leaving it scheduled on an unconfigured install costs nothing.
         */
        $schedule->command('fapshi:reconcile')
                ->everyFiveMinutes()
                ->withoutOverlapping();

        /*
         * Equipment loans: chase what is late. The first reminder goes once the
         * grace period after the due time has passed, then one a day at the
         * time set in Desk settings. Checking every five minutes is what lets
         * "half an hour after it was due" mean that, not "tomorrow".
         */
        $schedule->command('equipment:remind')
                ->everyFiveMinutes()
                ->withoutOverlapping();

        // Automatic WhatsApp messages; a no-op until a school connects its number.
        $schedule->command('whatsapp:work')
                ->everyTwoMinutes()
                ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
