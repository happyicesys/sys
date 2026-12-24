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

        // Next-visit voucher calls from a machine (lookups by phone number): per MACHINE, low enough that
        // working through numbers at one machine is slow, high enough for a queue of real customers. Checked
        // after the signature, so unsigned calls cannot use up a real board's allowance. Every board signs with
        // the same family of keys, so a second, per-address cap stops one caller rotating machine codes.
        RateLimiter::for('prepaid-voucher', function (Request $request) {
            $perMachine = max(4, (int) config('prepaid_voucher.lookups_per_minute', 12)) * 3;

            return [
                Limit::perMinute($perMachine)->by('prepaid-voucher:'.$request->route('code')),
                Limit::perMinute($perMachine * 4)->by('prepaid-voucher-ip:'.$request->ip()),
            ];
        });

        // Cash Back calls from a machine, the same shape as the voucher's (CASH_BACK_PLAN_2026-12-08.md). Wrong codes
        // also lock the field on that machine (CashBackLockout); this caps everything else.
        RateLimiter::for('cash-back', function (Request $request) {
            $perMachine = max(4, (int) config('cash_back.lookups_per_minute', 12)) * 3;

            return [
                Limit::perMinute($perMachine)->by('cash-back:'.$request->route('code')),
                Limit::perMinute($perMachine * 4)->by('cash-back-ip:'.$request->ip()),
            ];
        });

        // Device card rail: per MACHINE, not per IP — freezers on carrier SIMs can share
        // one NAT address. A card attempt polls ~40/min; 120 leaves room for a retry burst.
        RateLimiter::for('device-card', function (Request $request) {
            return Limit::perMinute(120)->by('device-card:'.$request->route('code'));
        });

        // Voucher and staff-card checks from a machine: guessing codes at speed is what this stops. Per machine
        // for the real board, and a wide per-address limit because many boards share one SIM operator address
        // and the machine code is the caller's own word.
        RateLimiter::for('machine-code-check', function (Request $request) {
            return [
                Limit::perMinute(30)->by('machine-code:'.(string) (is_scalar($request->input('vend_code')) ? $request->input('vend_code') : '').'|'.$request->ip()),
                Limit::perMinute(300)->by('machine-code-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('machine-log-upload', function (Request $request) {
            return [
                Limit::perMinute(6)->by('machine-log:'.$request->route('id')),
                Limit::perMinute(30)->by('machine-log-ip:'.$request->ip()),
            ];
        });

        // A driver keying a Grab order number in at the machine: per MACHINE (Vid), for the same NAT reason.
        // A real driver tries a few times; 30 a minute stops someone working through order numbers at one
        // machine to collect another customer's order (audit 2026-11-07 GRAB-01).
        RateLimiter::for('grab-order-lookup', function (Request $request) {
            return Limit::perMinute(30)->by('grab-order-lookup:'.(string) $request->input('Vid'));
        });
    }
}
