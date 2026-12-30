<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Config;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use App\Models\Web\TopbarSetting;
use App\Models\Web\SocialSetting;
use App\Models\ScheduleSetting;
use App\Models\Web\Page;
use App\Models\Language;
use App\Models\Setting;
use App\Models\Fee;
use App\Models\Income;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\PaymentPlanPayment;
use App\Observers\FeeObserver;
use App\Observers\IncomeObserver;
use App\Observers\ExpenseObserver;
use App\Observers\PayrollObserver;
use App\Observers\PaymentPlanPaymentObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // One per request: the mailbox loads each person's name once, and
        // the alerts it raises are collected in one place.
        $this->app->scoped(\App\Services\Mailbox\Members::class);
        $this->app->scoped(\App\Services\Mailbox\Alerts::class);
        // Results published in a request are announced once, together, at its end.
        $this->app->scoped(\App\Services\Academic\ResultsAnnouncer::class);
        $this->app->scoped(\App\Services\WhatsApp\News::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        //
        Schema::defaultStringLength(191);

        // Embed only the glyphs a PDF uses. DejaVu (the face that prints French
        // accents) is otherwise embedded whole, which made every statement PDF
        // about 900 KB; the payslip went from 880 KB to 27 KB this way.
        config(['dompdf.options.enable_font_subsetting' => true]);
        Paginator::useBootstrap();

        // Register observers for auto-mapping transactions
        Fee::observe(FeeObserver::class);
        Income::observe(IncomeObserver::class);
        Expense::observe(ExpenseObserver::class);
        Payroll::observe(PayrollObserver::class);
        PaymentPlanPayment::observe(PaymentPlanPaymentObserver::class);
        // Overpayments held on account 419 until used or refunded.
        \App\Models\StudentCredit::observe(\App\Observers\StudentCreditObserver::class);
        \App\Models\CreditApplication::observe(\App\Observers\StudentCreditObserver::class);
        // Receipts date the cash: earlier receipts post on their own days.
        \App\Models\PaymentReceipt::observe(\App\Observers\PaymentReceiptObserver::class);

        // Closes a resit request once its paper has been sat and marked, so a
        // spent resit stops reading as one still to come.
        \App\Models\SubjectMarking::observe(\App\Observers\SubjectMarkingObserver::class);
        // a result follows its attendance (recalculated when the request ends)
        \App\Models\StudentAttendance::observe(\App\Observers\StudentAttendanceObserver::class);

        // Every scheduler run leaves a timestamp, so the EdutrustPay screen can
        // say whether reports go out on their own or the scheduler was never
        // set up on this computer. See App\Services\EdutrustPay\SchedulerPulse.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            if ($event->command === 'schedule:run') {
                \App\Services\EdutrustPay\SchedulerPulse::beat();
            } elseif (app()->runningInConsole() && $event->command === \App\Services\EdutrustPay\SchedulerPulse::HOURLY) {
                \App\Services\EdutrustPay\SchedulerPulse::jobBeat();
            }
        });

        // Share view for Common Data
        if (\Schema::hasTable('languages')) {
            $user_languages = Language::where('status', '1')->get();
        } else {
            $user_languages = collect();
        }
        
        if (\Schema::hasTable('settings')) {
            $setting = Setting::where('status', '1')->first();
        } else {
            $setting = null;
        }
        
        if (\Schema::hasTable('topbar_settings')) {
            $topbarSetting = TopbarSetting::where('status', '1')->first();
        } else {
            $topbarSetting = null;
        }
        
        if (\Schema::hasTable('social_settings')) {
            $socialSetting = SocialSetting::where('status', '1')->first();
        } else {
            $socialSetting = null;
        }
        
        if (\Schema::hasTable('schedule_settings')) {
            $schedule_setting = ScheduleSetting::where('slug', 'fees-schedule')->first();
        } else {
            $schedule_setting = null;
        }
        
        if (\Schema::hasTable('pages') && \Schema::hasTable('languages')) {
            $version = Language::version();
            if ($version) {
                $footer_pages = Page::where('language_id', $version->id)
                                    ->where('status', '1')
                                    ->orderBy('id', 'asc')
                                    ->get();
            } else {
                $footer_pages = collect();
            }
        } else {
            $footer_pages = collect();
        }

        // Set Time Zone
        if($setting) {
            Config::set('app.timezone', $setting->time_zone);
            date_default_timezone_set($setting->time_zone);

            try {
                \DB::statement("SET time_zone = '" . $setting->time_zone . "'");
            } catch (\Exception $e) {
                $offset = \Carbon\Carbon::now()->format('P');
                \DB::statement("SET time_zone = '" . $offset . "'");
            }
        }

        View::share(['setting' => $setting, 'user_languages' => $user_languages, 'schedule_setting' => $schedule_setting, 'topbarSetting' => $topbarSetting, 'socialSetting' => $socialSetting, 'footer_pages' => $footer_pages]);
    }
}
