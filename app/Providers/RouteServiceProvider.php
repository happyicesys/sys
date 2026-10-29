<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/vends/customers';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            // Outside both groups: an uptime checker hits it every minute, so no
            // session, CSRF, throttle or visitor-log row per ping.
            Route::get('/health', \App\Http\Controllers\HealthController::class)->name('health');

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::none();
        });

        RateLimiter::for('client', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        // Device card rail: per MACHINE, not per IP — freezers on carrier SIMs can share
        // one NAT address. A card attempt polls ~40/min; 120 leaves room for a retry burst.
        RateLimiter::for('device-card', function (Request $request) {
            return Limit::perMinute(120)->by('device-card:'.$request->route('code'));
        });
    }
}
