<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */
    protected $middleware = [
        \App\Http\Middleware\CheckForMaintenanceMode::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\TrustProxies::class,
        // Each portal on its own address (config/portals.php); off unless set.
        \App\Http\Middleware\PortalHosts::class,
        \App\Http\Middleware\DDoSProtection::class,
        \App\Http\Middleware\SQLInjectionProtection::class,
        \App\Http\Middleware\SecurityHeaders::class,
        \App\Http\Middleware\TrackLoginAttempts::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\KeepMessages::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\Localization::class,
            \App\Http\Middleware\IsUserBanned::class,
            \App\Http\Middleware\UpdateLastSeen::class,
            // The audit trail: who asked for what, and how it ended.
            \App\Http\Middleware\RecordAction::class,
            // Actions that post money must come through the review dialog.
            \App\Http\Middleware\RequireReview::class,
            // Tells the loading screen that a file has arrived.
            \App\Http\Middleware\MarkFileDownload::class,
        ],

        'api' => [
            'throttle:30,1', // Reduced from 60 to 30 requests per minute
            'bindings',
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'XSS' => \App\Http\Middleware\XSSProtection::class,
        'license' => \App\Http\Middleware\LicenseVerification::class,
        'role' => \Spatie\Permission\Middlewares\RoleMiddleware::class,
        'permission' => \Spatie\Permission\Middlewares\PermissionMiddleware::class,
        'role_or_permission' => \Spatie\Permission\Middlewares\RoleOrPermissionMiddleware::class,
        'check.platform.fee' => \App\Http\Middleware\CheckPlatformFeePayment::class,
        'select.enrollment' => \App\Http\Middleware\SelectEnrollmentMiddleware::class,
        'own.password' => \App\Http\Middleware\RequireOwnPassword::class,
        'check.first.installment' => \App\Http\Middleware\CheckFirstInstallment::class,
        'class.hub.fees' => \App\Http\Middleware\ClassHubFeeGate::class,
        'applicant.active' => \App\Http\Middleware\EnsureApplicantIsActive::class,
    ];

    /**
     * The priority-sorted list of middleware.
     *
     * This forces non-global middleware to always be in the given order.
     *
     * @var array
     */
    protected $middlewarePriority = [
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \App\Http\Middleware\Authenticate::class,
        \Illuminate\Session\Middleware\AuthenticateSession::class,
        \Illuminate\Routing\Middleware\SubstituteBindings::class,
        \Illuminate\Auth\Middleware\Authorize::class,
    ];
}
