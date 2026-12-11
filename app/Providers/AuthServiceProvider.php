<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        // 'App\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        //
        Gate::before(function ($user, $ability) {
            return $user->is_admin == 1 ? true : null;
        });

        // A duty given on Staff Assignment opens its page, for its courses only
        // (App\Services\Academic\StaffDuties). Staff only: a student shares ids.
        Gate::before(function ($user, $ability) {
            if (!$user instanceof \App\User) {
                return null;
            }
            foreach (\App\Services\Academic\StaffDuties::all() as $duty => $d) {
                if (in_array($ability, $d['permissions'], true) && \App\Services\Academic\StaffDuties::has((int) $user->id, $duty)) {
                    return true;
                }
            }

            return null;
        });
    }
}
